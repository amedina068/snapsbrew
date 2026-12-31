/**
 * The proxy between the render browser and the network.
 *
 * The browser opens pages and images that a user selects. A page can send the
 * browser to an internal address with a redirect, a script, a form or a DNS
 * name that changes its address. A check of the first URL does not see that.
 * So Chrome sends every connection to this proxy. For each connection, the
 * proxy resolves the name one time, refuses private and reserved addresses,
 * and connects to the addresses that it checked.
 *
 * `php artisan snapsbrew:render-proxy` starts it. App\Rendering\RenderProxy
 * writes the variables and the Chrome flags. This file uses no packages.
 *
 *   RENDER_PROXY_LISTEN  host:port. Port 0 selects a free port.
 *   RENDER_PROXY_ALLOW   host:port list, comma separated, that skips the check.
 */
import dns from 'node:dns/promises'
import http from 'node:http'
import net from 'node:net'
import os from 'node:os'
import { pathToFileURL } from 'node:url'

// Keep these ranges equal to the ones that App\Rules\SafeUrl refuses.
const REFUSED = new net.BlockList()
for (const [address, prefix] of [
  ['0.0.0.0', 8], ['10.0.0.0', 8], ['100.64.0.0', 10], ['127.0.0.0', 8], ['169.254.0.0', 16], ['172.16.0.0', 12],
  ['192.0.0.0', 24], ['192.0.2.0', 24], ['192.88.99.0', 24], ['192.168.0.0', 16], ['198.18.0.0', 15],
  ['198.51.100.0', 24], ['203.0.113.0', 24], ['224.0.0.0', 4], ['240.0.0.0', 4],
  ['168.63.129.16', 32], // The Azure host agent. The address looks public.
]) REFUSED.addSubnet(address, prefix, 'ipv4')

// Only 2000::/3 is global. This also refuses ::1, fc00::/7, fe80::/10, the
// IPv4-mapped addresses and the NAT64 prefixes.
const GLOBAL_IPV6 = new net.BlockList()
GLOBAL_IPV6.addSubnet('2000::', 3, 'ipv6')
for (const [address, prefix] of [['2001::', 23], ['2001:db8::', 32], ['2002::', 16], ['3fff::', 20]]) {
  REFUSED.addSubnet(address, prefix, 'ipv6')
}

export function isPublicAddress(address) {
  switch (net.isIP(address)) {
    case 4: return !REFUSED.check(address, 'ipv4')
    case 6: return GLOBAL_IPV6.check(address, 'ipv6') && !REFUSED.check(address, 'ipv6')
    default: return false
  }
}

/**
 * Ask the DNS servers of the system for the addresses of a name, IPv4 first.
 *
 * `dns.lookup()` keeps a thread busy for each name, and Node has only four. A
 * page with a few names that get no answer then stops the pages of all other
 * users. `Resolver` uses no threads, and it stops after a short time.
 */
export const createResolve = ({ servers, timeout = 2000, tries = 2 } = {}) => async (host) => {
  const resolver = new dns.Resolver({ timeout, tries })
  if (servers) resolver.setServers(servers)

  const answers = await Promise.allSettled([resolver.resolve4(host), resolver.resolve6(host)])
  const addresses = answers.flatMap(({ value }) => value ?? [])
  if (addresses.length === 0) throw answers[0].reason ?? new Error('no address')

  return addresses
}

// Only the operator selects the allowed names, so they cannot fill the
// threads. This lookup also reads /etc/hosts, where such a name can be.
const systemLookup = async (host) => (await dns.lookup(host, { all: true, order: 'ipv4first' })).map(({ address }) => address)

// Node gives each address of a site 250 ms. A distant server needs more time,
// for example when the site also has IPv6 and the container does not.
const ATTEMPT_TIMEOUT = 3000

const systemAddresses = () => Object.values(os.networkInterfaces()).flat().map(({ address }) => address)

// The doctor opens this host in the render browser. The name does not exist in
// DNS, so the page loads only when the browser uses this proxy.
const SELF_TEST_HOST = 'render-proxy.invalid'

// These headers belong to one connection, not to the request.
const HOP_BY_HOP = ['connection', 'keep-alive', 'proxy-authenticate', 'proxy-authorization', 'proxy-connection', 'te', 'trailer', 'transfer-encoding', 'upgrade']

const endToEnd = (headers) => Object.fromEntries(Object.entries(headers).filter(([name]) => !HOP_BY_HOP.includes(name)))

export function createRenderProxy({
  allow = [],
  resolve = createResolve(),
  resolveAllowed = systemLookup,
  ownAddresses = systemAddresses,
  onConnect = () => {},
  timeout = 30_000,
  log = (line) => console.error(line),
} = {}) {
  const allowed = new Set(allow.map((origin) => origin.trim().toLowerCase()).filter(Boolean))

  /** The checked destination of a URL, as options for a Node connection. It throws when an address is refused. */
  const destination = async (url) => {
    const host = url.hostname.replace(/^\[|\]$/g, '')
    const port = Number(url.port || 80)
    const isAllowed = allowed.has(`${url.hostname}:${port}`)
    const addresses = net.isIP(host) ? [host] : await (isAllowed ? resolveAllowed : resolve)(host)

    if (addresses.length === 0) throw new Error('no address')

    if (!isAllowed) {
      // A local connection does not pass the firewall of this machine, so a
      // public address of the machine gives only its web server.
      const own = [80, 443].includes(port) ? [] : ownAddresses()

      if (!addresses.every((address) => isPublicAddress(address) && !own.includes(address))) throw new Error('refused address')
    }

    onConnect(addresses)

    // Node calls `lookup` in place of DNS, so it connects only to the checked addresses.
    const checked = addresses.map((address) => ({ address, family: net.isIP(address) }))

    return {
      host,
      port,
      autoSelectFamilyAttemptTimeout: ATTEMPT_TIMEOUT,
      lookup: (_, options, done) => (options.all ? done(null, checked) : done(null, checked[0].address, checked[0].family)),
    }
  }

  const refuse = (target, error) => log(`render-proxy: ${JSON.stringify(String(target).slice(0, 200))}: ${error.code ?? error.message}`)

  const server = http.createServer(async (request, response) => {
    // The health check of the doctor and of the container.
    if (request.url === '/') return response.end('Snapsbrew render proxy\n')

    // Close the connection for each error, with no reason. Then the browser
    // reports a failed page, and the page learns nothing about the network.
    const fail = (error) => {
      refuse(request.url, error)
      request.socket.destroy()
    }

    try {
      const url = new URL(request.url)
      if (url.protocol !== 'http:') throw new Error('refused scheme')

      if (url.hostname === SELF_TEST_HOST) return response.end('Snapsbrew render proxy\n')

      const target = await destination(url)
      if (request.socket.destroyed) return

      const upstream = http.request({
        ...target,
        method: request.method,
        path: url.pathname + url.search,
        headers: { ...endToEnd(request.headers), host: url.host },
        agent: false,
        timeout,
      })
      upstream.on('timeout', () => upstream.destroy(new Error('timeout')))
      upstream.on('error', fail)
      upstream.on('response', (answer) => {
        answer.on('error', fail)
        try {
          response.writeHead(answer.statusCode, endToEnd(answer.headers))
          answer.pipe(response)
        } catch (error) {
          upstream.destroy(error)
        }
      })
      response.on('close', () => upstream.destroy())
      request.pipe(upstream)
    } catch (error) {
      fail(error)
    }
  })

  // Chrome uses CONNECT for https and for WebSocket.
  server.on('connect', async (request, client, head) => {
    const fail = (error) => {
      refuse(request.url, error)
      client.end('HTTP/1.1 502 Bad Gateway\r\nConnection: close\r\nContent-Length: 0\r\n\r\n')
    }
    client.on('error', () => client.destroy())

    try {
      if (!/^(\[[0-9a-f:.]+\]|[^\s:/?#@[\]\\]+):\d{1,5}$/i.test(request.url)) throw new Error('bad target')

      const target = await destination(new URL(`http://${request.url}`))
      if (client.destroyed) return

      const upstream = net.connect(target)
      let open = false
      upstream.setTimeout(timeout, () => upstream.destroy(new Error('timeout')))
      upstream.on('connect', () => {
        open = true
        client.write('HTTP/1.1 200 Connection Established\r\n\r\n')
        upstream.write(head)
        upstream.pipe(client).pipe(upstream)
      })
      upstream.on('error', (error) => (open ? client.destroy() : fail(error)))
      upstream.on('close', () => open && client.destroy())
      client.on('close', () => upstream.destroy())
    } catch (error) {
      fail(error)
    }
  })

  server.on('clientError', (_, socket) => socket.destroy())

  return server
}

if (process.argv[1] && import.meta.url === pathToFileURL(process.argv[1]).href) {
  const { hostname, port } = new URL(`http://${process.env.RENDER_PROXY_LISTEN || '127.0.0.1:3128'}`)
  const server = createRenderProxy({ allow: (process.env.RENDER_PROXY_ALLOW ?? '').split(',') })

  server.on('error', (error) => {
    console.error(`render-proxy: ${error.message}`)
    process.exit(1)
  })
  // RenderProxy::start() reads the port from this line.
  server.listen(Number(port || 80), hostname.replace(/^\[|\]$/g, ''), () => console.log(`listening on port ${server.address().port}`))

  // The renderer that starts a proxy for one render keeps stdin open. When
  // that PHP process stops, stdin closes and the proxy stops too.
  if (process.env.RENDER_PROXY_UNTIL_STDIN_CLOSES) {
    process.stdin.resume().on('close', () => process.exit(0)).on('end', () => process.exit(0))
  }

  for (const signal of ['SIGTERM', 'SIGINT']) process.on(signal, () => process.exit(0))
}
