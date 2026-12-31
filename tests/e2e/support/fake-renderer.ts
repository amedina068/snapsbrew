import { createServer } from 'node:http'

// The smallest PNG: one transparent pixel.
const png = Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==', 'base64')

export type FakeRenderer = { lastHtml: () => string, close: () => Promise<void> }

// Answers POST /screenshot as browserless does, with an image of one pixel. It
// keeps the last HTML, so a spec can read what a real renderer gets.
export async function startFakeRenderer(): Promise<FakeRenderer> {
  const port = Number(process.env.E2E_RENDERER_PORT ?? Number(process.env.E2E_PORT ?? '8787') + 10)
  let html = ''

  const server = createServer(async (request, response) => {
    const chunks: Buffer[] = []
    for await (const chunk of request) {
      chunks.push(chunk)
    }
    html = JSON.parse(Buffer.concat(chunks).toString()).html
    response.writeHead(200, { 'Content-Type': 'image/png' }).end(png)
  })

  await new Promise<void>((resolve, reject) => {
    server.once('error', reject).listen(port, '127.0.0.1', resolve)
  })

  return {
    lastHtml: () => html,
    close: () => new Promise((resolve) => { server.close(() => resolve()); server.closeAllConnections() }),
  }
}
