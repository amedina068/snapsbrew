// Starts an image with the first `docker run` command of the README. Then it
// creates the owner, saves a starter template in the editor and makes a snap,
// all with a real browser. The test changes only the name of the image, so it
// finds a default that does not work.
//
//   docker build -t snapsbrew:test .
//   node tests/docker/readme-command.mjs snapsbrew:test
//
// The command uses the container "snapsbrew", the volume "snapsbrew" and the
// port 8080. If the container or the volume exists on this computer, the test
// stops and does not change it. Set E2E_BROWSER_CHANNEL=chrome to use the
// installed Google Chrome.
import { execFileSync, spawnSync } from 'node:child_process'
import { readFileSync } from 'node:fs'
import { chromium, expect } from '@playwright/test'

const image = process.argv[2]
if (!image) {
  throw new Error('Give the image, for example snapsbrew:test')
}

const command = readFileSync(new URL('../../README.md', import.meta.url), 'utf8').match(/^docker run .*$/m)[0]
const args = command.split(' ').slice(1)
expect(args.pop(), 'the last word of the README command').toBe('ghcr.io/amedina068/snapsbrew')

const docker = (...list) => execFileSync('docker', list, { encoding: 'utf8' })
const exists = kind => spawnSync('docker', [kind, 'inspect', 'snapsbrew']).status === 0
if (exists('container') || exists('volume')) {
  throw new Error('This computer has a container or a volume with the name "snapsbrew". The test does not change it.')
}

const logs = () => {
  const { stdout, stderr } = spawnSync('docker', ['logs', 'snapsbrew'], { encoding: 'utf8' })
  return stdout + stderr
}

async function waitFor(what, read) {
  const end = Date.now() + 180_000
  while (Date.now() < end) {
    const value = read()
    if (value) {
      return value
    }
    await new Promise(resolve => setTimeout(resolve, 1000))
  }
  throw new Error(`No ${what} after 180 seconds`)
}

let browser
try {
  console.log(command)
  docker('run', ...args.slice(1), image)
  const setupUrl = await waitFor('setup URL in the log', () => logs().match(/http\S+\/setup\?token=\w+/)?.[0])
  await waitFor('healthy container', () => docker('inspect', '-f', '{{.State.Health.Status}}', 'snapsbrew').trim() === 'healthy')
  const { origin } = new URL(setupUrl)
  console.log(`ok    the log shows the setup URL at ${origin}`)

  browser = await chromium.launch({ channel: process.env.E2E_BROWSER_CHANNEL || undefined })
  const page = await browser.newPage()
  // The test needs no other host, for example the fonts of Google.
  await page.route(url => url.origin !== origin, route => route.abort())

  await page.goto(setupUrl)
  await page.getByLabel('Your name').fill('Owner')
  await page.getByLabel('Email address').fill('owner@example.com')
  await page.getByLabel('Password', { exact: true }).fill('a-long-password-1')
  await page.getByLabel('Confirm password').fill('a-long-password-1')
  await page.getByRole('button', { name: 'Create the owner account' }).click()
  await page.waitForURL(url => !url.pathname.startsWith('/setup'))
  console.log('ok    the setup page creates the owner')

  // The setup page adds the starter templates.
  const starter = page.getByRole('link', { name: 'Starter: Link preview' }).first()
  await expect(async () => {
    await page.goto(`${origin}/templates`)
    await expect(starter).toBeVisible({ timeout: 1000 })
  }).toPass({ timeout: 90_000 })
  await starter.click()
  await page.waitForURL(/\/templates\/[0-9a-f-]{36}$/)
  const template = page.url()
  await page.goto(`${template}/editor`)
  // The editor is a Vue app. Its buttons work after the mount.
  await page.locator('#app[data-v-app]').waitFor({ state: 'attached' })

  const oldTitle = (await page.locator('button:has(span.font-semibold)').first().innerText()).trim()
  const newTitle = `${oldTitle} saved`
  await page.getByRole('button', { name: oldTitle, exact: true }).click()
  await page.keyboard.press('ControlOrMeta+A')
  await page.keyboard.type(newTitle)
  await page.keyboard.press('Enter')
  const answer = page.waitForResponse(response => response.request().method() === 'PATCH')
  await page.getByRole('button', { name: 'Save', exact: true }).click()
  expect((await answer).status(), 'the status of the save').toBe(200)

  await page.reload()
  await expect(page.getByRole('button', { name: newTitle, exact: true })).toBeVisible()
  console.log('ok    the editor saves a starter template, and the change is there after a reload')

  await page.goto(`${template}/generate`)
  await page.getByRole('button', { name: 'Generate snap' }).click()
  await expect(page.getByAltText('Generated snap').first()).toBeVisible({ timeout: 90_000 })
  console.log('ok    the starter template makes a snap')
} catch (error) {
  console.log(logs().split('\n').slice(-60).join('\n'))
  throw error
} finally {
  await browser?.close()
  spawnSync('docker', ['rm', '-f', 'snapsbrew'])
  spawnSync('docker', ['volume', 'rm', 'snapsbrew'])
}
