// @vitest-environment node
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import dgram from 'node:dgram'
import http from 'node:http'
import net from 'node:net'
import { createRenderProxy, createResolve, isPublicAddress } from '../../resources/render-proxy/render-proxy.mjs'

const listen = (server) => new Promise((resolve) => server.listen(0, '127.0.0.1', () => resolve(server.address().port)))

/** Send one plain request through the proxy. The result is null when the proxy closes the connection. */
const get = (port, url, headers = {}) => new Promise((resolve) => {
  http.get({ host: '127.0.0.1', port, path: url, headers, agent: false }, (response) => {
    let body = ''
    response.on('data', (chunk) => { body += chunk })
    response.on('end', () => resolve({ status: response.statusCode, headers: response.headers, body }))
  }).on('error', () => resolve(null))
})

/** Open a tunnel, as Chrome does for https and WebSocket. The result is the status line and the first bytes. */
const tunnel = (port, target, send = '') => new Promise((resolve) => {
  const socket = net.connect(port, '127.0.0.1', () => socket.write(`CONNECT ${target} HTTP/1.1\r\nHost: ${target}\r\n\r\n`))
  let data = ''
  socket.on('data', (chunk) => {
    data += chunk
    if (send && data.includes('\r\n\r\n')) {
      socket.write(send)
      send = ''
    }
  })
  socket.on('close', () => resolve(data))
  socket.on('error', () => resolve(data))
})

describe('isPublicAddress', () => {
  it.each([
    '0.0.0.0', '10.1.2.3', '100.64.0.1', '100.100.100.200', '127.0.0.1', '127.9.9.9', '168.63.129.16', '169.254.169.254',
    '172.16.0.1', '172.31.255.255', '192.0.0.192', '192.168.1.1', '198.18.0.1', '224.0.0.1', '240.0.0.1', '255.255.255.255',
    '::', '::1', '::ffff:127.0.0.1', '::ffff:8.8.8.8', '64:ff9b::7f00:1', '64:ff9b:1::1', 'fc00::1', 'fd00:ec2::254', 'fe80::1',
    'fec0::1', 'ff02::1', '2001::1', '2001:db8::1', '2002:7f00:1::', '3fff::1', 'localhost', '',
  ])('refuses %s', (address) => {
    expect(isPublicAddress(address)).toBe(false)
  })

  it.each(['1.1.1.1', '8.8.8.8', '100.63.255.255', '100.128.0.1', '172.32.0.1', '2606:4700:4700::1111', '2001:4860:4860::8888'])('accepts %s', (address) => {
    expect(isPublicAddress(address)).toBe(true)
  })
})

describe('createResolve', () => {
  let server, servers

  /** A DNS server that answers `ok.example` with 192.0.2.7 and gives no answer for `dead*`. */
  beforeEach(async () => {
    server = dgram.createSocket('udp4')
    server.on('message', (query, from) => {
      if (query.includes('dead')) return
      const end = query.indexOf(0, 12) + 5
      const isA = query.readUInt16BE(end - 4) === 1
      const header = Buffer.from([query[0], query[1], 0x81, 0x80, 0, 1, 0, isA ? 1 : 0, 0, 0, 0, 0])
      const answer = isA ? Buffer.from([0xc0, 12, 0, 1, 0, 1, 0, 0, 0, 9, 0, 4, 192, 0, 2, 7]) : Buffer.alloc(0)
      server.send(Buffer.concat([header, query.subarray(12, end), answer]), from.port, from.address)
    })
    await new Promise((resolve) => server.bind(0, '127.0.0.1', resolve))
    servers = [`127.0.0.1:${server.address().port}`]
  })

  afterEach(() => server.close())

  it('answers while many other names wait for a dead DNS server', async () => {
    const resolve = createResolve({ servers, timeout: 1000, tries: 1 })
    const dead = Array.from({ length: 100 }, (_, index) => resolve(`dead${index}.example`).then(() => 'address', () => 'error'))
    let waiting = true
    const done = Promise.all(dead).then((results) => { waiting = false; return results })

    expect(await resolve('ok.example')).toEqual(['192.0.2.7'])
    expect(waiting).toBe(true)
    expect(new Set(await done)).toEqual(new Set(['error']))
  })
})

describe('the render proxy', () => {
  let internal, internalPort, hits, proxy, proxyPort, answers

  const start = async (options = {}) => {
    proxy = createRenderProxy({ resolve: async (host) => answers[host] ?? [], resolveAllowed: async (host) => answers[host] ?? [], log: () => {}, ...options })
    proxyPort = await listen(proxy)
  }

  beforeEach(async () => {
    hits = []
    answers = {}
    internal = http.createServer((request, response) => {
      hits.push(`${request.method} ${request.url} ${request.headers.host}`)
      response.setHeader('Set-Cookie', ['a=1', 'b=2'])
      response.end('internal')
    })
    internal.on('connection', () => hits.push('connection'))
    internalPort = await listen(internal)
  })

  afterEach(() => {
    for (const server of [internal, proxy]) {
      server?.closeAllConnections()
      server?.close()
    }
  })

  it.each([
    ['127.0.0.1'], ['127.1'], ['2130706433'], ['0x7f000001'], ['0177.0.0.1'], ['0.0.0.0'], ['[::1]'], ['[::ffff:127.0.0.1]'], ['127.0.0.1.'],
  ])('refuses each form of an internal address: %s', async (host) => {
    await start()

    expect(await get(proxyPort, `http://${host}:${internalPort}/x`)).toBeNull()
    expect(await tunnel(proxyPort, `${host}:${internalPort}`)).toMatch(/^HTTP\/1\.1 502 /)
    expect(hits).toEqual([])
  })

  it('refuses a name that resolves to an internal address, also when only one address is internal', async () => {
    await start()
    answers['inside.example'] = ['127.0.0.1']
    answers['mixed.example'] = ['93.184.216.34', '127.0.0.1']

    for (const host of ['inside.example', 'mixed.example', 'unknown.example']) {
      expect(await get(proxyPort, `http://${host}:${internalPort}/`)).toBeNull()
      expect(await tunnel(proxyPort, `${host}:${internalPort}`)).toMatch(/^HTTP\/1\.1 502 /)
    }
    expect(hits).toEqual([])
  })

  it('resolves a name one time and connects to the address that it checked', async () => {
    let calls = 0
    // The second answer is internal, as in a DNS rebinding attack.
    const resolve = async () => (++calls === 1 ? ['93.184.216.34'] : ['127.0.0.1'])
    const connected = []
    // The error stops the proxy before it opens a connection to the public address.
    const onConnect = (addresses) => {
      connected.push(...addresses)
      throw new Error('stop')
    }
    await start({ resolve, onConnect })

    await get(proxyPort, `http://rebind.example:${internalPort}/`)

    expect(calls).toBe(1)
    expect(connected).toEqual(['93.184.216.34'])
    expect(hits).toEqual([])
  })

  it('gives a distant server more time than the 250 ms of Node', async () => {
    const stop = () => { throw new Error('stop') }
    const request = vi.spyOn(http, 'request').mockImplementation(stop)
    const connect = vi.spyOn(net, 'connect').mockImplementation(stop)
    await start({ resolve: async () => ['93.184.216.34', '2606:2800:220:1::1'] })
    // The spies also replace the client functions of this test, so call the handlers of the proxy.
    const socket = { destroyed: false, on: () => {}, destroy: () => {}, end: () => {} }
    proxy.emit('request', { url: 'http://far.example/', headers: {}, method: 'GET', socket }, {})
    proxy.emit('connect', { url: 'far.example:443' }, socket, Buffer.alloc(0))

    await vi.waitFor(() => expect(connect).toHaveBeenCalled())
    for (const spy of [request, connect]) {
      expect(spy.mock.calls[0][0].autoSelectFamilyAttemptTimeout).toBe(3000)
    }
  })

  it('reads the system lookup only for an allowed origin', async () => {
    const asked = []
    answers['app.internal'] = ['127.0.0.1']
    await start({
      allow: [`app.internal:${internalPort}`],
      resolve: async (host) => { asked.push(host); return [] },
      resolveAllowed: async (host) => answers[host],
    })

    expect((await get(proxyPort, `http://app.internal:${internalPort}/`)).status).toBe(200)
    expect(await get(proxyPort, `http://app.internal:${internalPort + 1}/`)).toBeNull()
    expect(asked).toEqual(['app.internal'])
  })

  it('refuses the other ports of a public address of this machine', async () => {
    await start({ ownAddresses: () => ['93.184.216.34'] })

    expect(await tunnel(proxyPort, '93.184.216.34:9200')).toMatch(/^HTTP\/1\.1 502 /)
  })

  it('opens an allowed origin, and only on its port', async () => {
    answers['assets.internal'] = ['127.0.0.1']
    await start({ allow: [`assets.internal:${internalPort}`] })

    const response = await get(proxyPort, `http://assets.internal:${internalPort}/storage/a.png?b=1`, { 'Proxy-Connection': 'keep-alive' })

    expect(response.status).toBe(200)
    expect(response.body).toBe('internal')
    expect(response.headers['set-cookie']).toEqual(['a=1', 'b=2'])
    expect(hits).toContain(`GET /storage/a.png?b=1 assets.internal:${internalPort}`)
    expect(await get(proxyPort, `http://assets.internal:${internalPort + 1}/`)).toBeNull()
    expect(await get(proxyPort, `http://127.0.0.1:${internalPort}/`)).toBeNull()
  })

  it('tunnels to an allowed origin', async () => {
    answers['assets.internal'] = ['127.0.0.1']
    await start({ allow: [`ASSETS.internal:${internalPort}`] })

    const data = await tunnel(proxyPort, `assets.internal:${internalPort}`, 'GET /t HTTP/1.1\r\nHost: t\r\nConnection: close\r\n\r\n')

    expect(data).toMatch(/^HTTP\/1\.1 200 /)
    expect(data).toContain('internal')
  })

  it('answers a direct request for the health check, and refuses other schemes', async () => {
    await start()

    expect((await get(proxyPort, '/')).status).toBe(200)
    expect((await get(proxyPort, 'http://render-proxy.invalid/')).status).toBe(200)
    expect(await get(proxyPort, 'ftp://example.com/')).toBeNull()
    expect(await get(proxyPort, 'file:///etc/passwd')).toBeNull()
  })

  it('does not stop when a client sends a bad request or closes early', async () => {
    await start()

    for (const target of ['', ':', 'a:b', 'user@127.0.0.1:80', '127.0.0.1', '127.0.0.1:99999']) {
      expect(await tunnel(proxyPort, target)).not.toMatch(/^HTTP\/1\.1 200 /)
    }
    net.connect(proxyPort, '127.0.0.1').on('connect', function () { this.write('CONNECT x.example:443 HTTP/1.1\r\n\r\n'); this.destroy() })

    expect((await get(proxyPort, '/')).status).toBe(200)
  })
})
