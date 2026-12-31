import { createHmac } from 'node:crypto'
import { readFileSync } from 'node:fs'
import { expectAccessible } from './accessibility'
import { expect, signIn, test, waitForVue } from './fixtures'

// The fixed UUIDs of database/seeders/E2eSeeder.php.
const uuid = (number: number) => `00000000-0000-4000-8000-${String(number).padStart(12, '0')}`

const template = `/templates/${uuid(1)}`
const collection = `/collections/${uuid(2)}`

const publicPages = {
  login: '/login',
  register: '/register',
  'forgot password': '/forgot-password',
  'reset password': '/reset-password/token?email=e2e@example.test',
  documentation: '/documentation',
  'API reference': '/documentation/api-reference',
  'rate limits': '/documentation/rate-limit',
  troubleshooting: '/documentation/troubleshooting',
  'MCP guide': '/documentation/guides/mcp',
  'embedded forms guide': '/documentation/guides/embedded-forms',
  'signed URLs guide': '/documentation/guides/signed-urls',
  'snaps endpoints': '/documentation/snaps',
  'templates endpoints': '/documentation/templates',
}

const dashboardPages = {
  dashboard: '/dashboard',
  account: '/account',
  'usage logs': '/logs',
  'usage log': `/logs/${uuid(8)}`,
  collections: '/collections',
  'new collection': '/collections/new',
  collection,
  'collection templates': `${collection}/templates/new`,
  'collection forms': `${collection}/forms`,
  'collection form': `${collection}/forms/${uuid(4)}`,
  'collection form editor': `${collection}/forms/${uuid(4)}/edit`,
  fonts: '/fonts',
  snaps: '/snapshots',
  snap: `/snapshots/${uuid(6)}`,
  screenshots: '/screenshots',
  'new screenshot': '/screenshots/new',
  screenshot: `/screenshots/${uuid(7)}`,
  templates: '/templates',
  'new template': '/templates/new',
  template,
  'template settings': `${template}/edit`,
  'template editor': `${template}/editor`,
  'generate a snap': `${template}/generate`,
  'template forms': `${template}/forms`,
  'template form': `${template}/forms/${uuid(3)}`,
  'template form editor': `${template}/forms/${uuid(3)}/edit`,
  imports: `${template}/imports`,
  'new import': `${template}/imports/create`,
  import: `${template}/imports/${uuid(5)}`,
  'instance users': '/admin/users',
  'instance settings': '/admin/settings',
}

async function open(page: Parameters<typeof waitForVue>[0], path: string) {
  const response = await page.goto(path)

  expect(response?.status(), path).toBe(200)
  // A redirect would scan another page.
  expect(new URL(page.url()).pathname).toBe(new URL(path, page.url()).pathname)
  await waitForVue(page)
}

test.describe('public pages', () => {
  for (const [name, path] of Object.entries(publicPages)) {
    test(`${name} is accessible`, async ({ page }) => {
      await open(page, path)
      await expectAccessible(page)
    })
  }
})

test.describe('dashboard', () => {
  test.beforeEach(async ({ page }) => {
    await signIn(page)
    await expect(page).toHaveURL(/\/dashboard$/)
  })

  for (const [name, path] of Object.entries(dashboardPages)) {
    test(`${name} is accessible`, async ({ page }) => {
      await open(page, path)
      await expectAccessible(page)
    })
  }

  test('the embedded form is accessible', async ({ page }) => {
    await open(page, `${template}/forms/${uuid(3)}`)
    const html = await page.content()
    const address = html.match(/https?:\/\/[^"'\s<]*\/embedded-form\/[^"'\s<]*signature=\w+/)?.[0]
    expect(address, 'the signed address of the form').toBeTruthy()

    await open(page, address!.replaceAll('&amp;', '&'))
    await expectAccessible(page)
  })
})

test('the onboarding wizard is accessible', async ({ page }) => {
  await open(page, '/register')
  await page.getByLabel('Email address').fill(`accessibility-${Date.now()}@example.test`)
  await page.getByLabel('Password').fill('e2e-Password-123!')
  await page.getByRole('button', { name: 'Create free account' }).click()
  await expect(page.getByRole('heading', { name: 'Welcome aboard' })).toBeVisible()
  await expectAccessible(page)

  await page.getByLabel('Your name').fill('New E2E User')
  await page.getByLabel('Company name').fill('New E2E Diner')
  await page.getByRole('button', { name: 'Continue' }).click()
  await expect(page.getByRole('heading', { name: 'What are you making?' })).toBeVisible()
  // A selected category has other colors.
  await page.getByRole('button', { pressed: false }).first().click()
  await expectAccessible(page)

  // The spec stops before "Finish", which renders an image.
  await page.getByRole('button', { name: 'Continue' }).click()
  await expect(page.getByRole('heading', { name: 'Bring the crew' })).toBeVisible()
  await expectAccessible(page)
})

test.describe('setup', () => {
  // The fixture blocks each origin that is not the base URL.
  test.use({ baseURL: `http://127.0.0.1:${process.env.E2E_SETUP_PORT}` })

  test('setup without a token is accessible', async ({ page }) => {
    await open(page, '/setup')
    await expect(page.getByRole('heading', { name: 'Snapsbrew is not set up yet' })).toBeVisible()
    await expectAccessible(page)
  })

  test('setup with the token is accessible', async ({ page }) => {
    // The same token as App\Support\InstanceSetup.
    const key = readFileSync('.env.e2e', 'utf8').match(/^APP_KEY=(.+)$/m)![1]
    const token = createHmac('sha256', key)
      .update('snapsbrew-setup')
      .digest('hex')
      .slice(0, 32)

    await open(page, `/setup?token=${token}`)
    await expect(page.getByRole('heading', { name: 'Set up your instance' })).toBeVisible()
    await expectAccessible(page)
  })
})
