import type { Page } from '@playwright/test'
import { editorTemplateTitle, emptyTemplateTitle, expect, repeatedIdsTemplateTitle, signIn, test, waitForVue } from './fixtures'
import { startFakeRenderer, type FakeRenderer } from './support/fake-renderer'

let renderer: FakeRenderer

test.beforeAll(async () => { renderer = await startFakeRenderer() })
test.afterAll(() => renderer.close())

// The seeded template has two text layers, "headline" and "subtitle". The specs
// share it, so each spec writes its own text and reads the other values first.
const canvas = (page: Page) => page.locator('#editor-content')
const textField = (page: Page) => page.getByRole('textbox', { name: 'Text', exact: true })
const layerRow = (page: Page, key: string) => page.getByRole('button').filter({ hasText: key }).first()

async function selectLayer(page: Page, key: string) {
  await layerRow(page, key).click()
  await expect(page.getByTitle('Layer name')).toHaveValue(key)
}

async function layerText(page: Page, key: string) {
  await selectLayer(page, key)
  return textField(page).inputValue()
}

// Selects the old text and types the new text with the keyboard, as a person
// does. The focus stays in the field, so the browser sends no change event yet.
async function typeText(page: Page, text: string) {
  await textField(page).click()
  await page.keyboard.press('ControlOrMeta+A')
  await page.keyboard.type(text)
}

async function save(page: Page) {
  const saved = page.waitForResponse((response) => response.request().method() === 'PATCH')
  await page.getByRole('button', { name: 'Save', exact: true }).click()
  expect((await saved).status()).toBe(200)
  await expect(page.getByRole('button', { name: 'Save', exact: true })).toBeEnabled()
}

async function reload(page: Page) {
  await page.reload()
  await waitForVue(page)
}

// Accepts the "unsaved changes" question of the browser and tells if it came.
async function reloadAsks(page: Page) {
  let asked = false
  page.once('dialog', async (dialog) => {
    asked = dialog.type() === 'beforeunload'
    await dialog.accept()
  })
  await page.reload()
  return asked
}

async function openEditor(page: Page, title: string) {
  await page.goto('/templates')
  await page.getByRole('link', { name: title, exact: true }).click()
  await expect(page).toHaveURL(/\/templates\/[0-9a-f-]{36}$/)
  await page.goto(`${page.url()}/editor`)
  await waitForVue(page)
}

test.beforeEach(async ({ page }) => {
  await signIn(page)
  await expect(page).toHaveURL(/\/dashboard$/)
  await openEditor(page, editorTemplateTitle)
})

test('a new text layer keeps the text of the inspector', async ({ page }) => {
  const addLayer = page.getByRole('button', { name: 'Add layer' })
  await addLayer.focus()
  await expect(addLayer).toBeFocused()
  await page.keyboard.press('Enter')
  await page.getByRole('menuitem', { name: /Text layer/ }).click()

  const key = await page.getByTitle('Layer name').inputValue()
  await typeText(page, 'Café 👩‍👩‍👧 日本')
  await page.keyboard.press('Tab')
  await expect(canvas(page)).toContainText('Café 👩‍👩‍👧 日本')

  await save(page)
  await reload(page)
  expect(await layerText(page, key)).toBe('Café 👩‍👩‍👧 日本')
})

test('a click on another layer of the canvas keeps the text in its own layer', async ({ page }) => {
  const subtitle = await layerText(page, 'subtitle')
  await selectLayer(page, 'headline')
  await typeText(page, 'Typed before the click')
  await canvas(page).getByText(subtitle, { exact: true }).click()
  await expect(page.getByTitle('Layer name')).toHaveValue('subtitle')

  await save(page)
  await reload(page)
  expect(await layerText(page, 'headline')).toBe('Typed before the click')
  expect(await layerText(page, 'subtitle')).toBe(subtitle)
})

test('the Duplicate button of the canvas copies the text that the person typed', async ({ page }) => {
  await selectLayer(page, 'headline')
  await typeText(page, 'Typed before the copy')
  // The click lands on the icon, not on the text of the button.
  await canvas(page).getByRole('button', { name: 'Duplicate layer' }).locator('svg').click()

  await expect(textField(page)).toHaveValue('Typed before the copy')
  expect(await layerText(page, 'headline')).toBe('Typed before the copy')
})

test('the weight, the style and the tracking stay after a save', async ({ page }) => {
  await selectLayer(page, 'headline')
  await page.getByLabel('Weight').fill('700')
  await page.getByLabel('Style', { exact: true }).selectOption('italic')
  await page.getByLabel('Tracking').fill('5')
  await page.keyboard.press('Tab')

  const text = canvas(page).getByText(await textField(page).inputValue(), { exact: true })
  await expect(text).toHaveCSS('font-weight', '700')
  await expect(text).toHaveCSS('font-style', 'italic')
  await expect(text).toHaveCSS('letter-spacing', '5px')

  await save(page)
  await reload(page)
  await selectLayer(page, 'headline')
  await expect(page.getByLabel('Weight')).toHaveValue('700')
  await expect(page.getByLabel('Style', { exact: true })).toHaveValue('italic')
  await expect(page.getByLabel('Tracking')).toHaveValue('5')
})

test('the shadow of a layer reaches the renderer', async ({ page }) => {
  await selectLayer(page, 'headline')
  await page.getByRole('button', { name: 'Add shadow' }).click()
  await page.locator('#shadow_blur').fill('17')
  await page.keyboard.press('Tab')
  await save(page)

  expect(renderer.lastHtml()).toMatch(/box-shadow:\s*0px 4px 17px 1px/)
})

test('a reload asks first when the text field has an edit', async ({ page }) => {
  await selectLayer(page, 'headline')
  await typeText(page, 'Not saved')

  expect(await reloadAsks(page)).toBe(true)
})

test('a reload asks first when the person typed during a slow save', async ({ page }) => {
  let release = () => {}
  const held = new Promise<void>((resolve) => { release = resolve })
  await page.route('**/api/v1/templates/*', async (route) => {
    await held
    await route.continue()
  })

  await selectLayer(page, 'headline')
  await typeText(page, 'In the save')
  const saved = page.waitForResponse((response) => response.request().method() === 'PATCH')
  await page.getByRole('button', { name: 'Save', exact: true }).click()
  await expect(page.getByRole('button', { name: 'Saving…' })).toBeVisible()
  await typeText(page, 'After the save')
  await page.keyboard.press('Tab')
  release()
  expect((await saved).status()).toBe(200)
  await expect(page.getByRole('button', { name: 'Save', exact: true })).toBeVisible()

  expect(await reloadAsks(page)).toBe(true)
})

test('a reload does not ask after a complete save', async ({ page }) => {
  await selectLayer(page, 'headline')
  await typeText(page, 'Saved')
  await save(page)

  expect(await reloadAsks(page)).toBe(false)
})

test('two saved layers with the same id keep their own text', async ({ page }) => {
  await openEditor(page, repeatedIdsTemplateTitle)
  await expect(canvas(page)).toContainText('First text')
  await expect(canvas(page)).toContainText('Second text')

  await selectLayer(page, 'subtitle')
  await typeText(page, 'Only the second')
  await save(page)
  expect(renderer.lastHtml()).toContain('First text')
  expect(renderer.lastHtml()).toContain('Only the second')

  await reload(page)
  expect(await layerText(page, 'headline')).toBe('First text')
  expect(await layerText(page, 'subtitle')).toBe('Only the second')
})

test('a layer that the person adds after a removal does not block the save', async ({ page }) => {
  const addTextLayer = async () => {
    await page.getByRole('button', { name: 'Add layer' }).click()
    await page.getByRole('menuitem', { name: /Text layer/ }).click()
    return page.getByTitle('Layer name').inputValue()
  }
  await openEditor(page, emptyTemplateTitle)

  const first = await addTextLayer()
  await addTextLayer()
  await addTextLayer()
  await layerRow(page, first).getByTitle('Delete layer').click()
  await page.getByTitle('Confirm delete').click()
  await addTextLayer()
  await typeText(page, 'Added last')

  await save(page)
  expect(renderer.lastHtml()).toContain('Added last')
})

test('a save after the session ended asks to sign in, and then keeps the work', async ({ page, context }) => {
  await selectLayer(page, 'headline')
  await typeText(page, 'Typed before the session ended')
  await context.clearCookies()

  await page.getByRole('button', { name: 'Save', exact: true }).click()
  await expect(page.getByRole('alert')).toContainText('Your session ended, so your changes are not saved.')

  const opened = context.waitForEvent('page')
  await page.getByRole('link', { name: 'Sign in in a new tab' }).click()
  const tab = await opened
  await expect(tab).toHaveURL(/\/login$/)
  await signIn(tab)
  await expect(tab).toHaveURL(/\/dashboard$/)
  await tab.close()

  await save(page)
  await expect(page.getByRole('alert')).toHaveCount(0)
  await reload(page)
  expect(await layerText(page, 'headline')).toBe('Typed before the session ended')
})

test('Publish saves the edits first, and does not publish when the save fails', async ({ page }) => {
  const publishes: string[] = []
  page.on('request', (request) => {
    if (request.method() === 'POST' && request.url().endsWith('/publish')) publishes.push(request.url())
  })
  const questions: string[] = []
  page.on('dialog', async (dialog) => {
    questions.push(dialog.message())
    await dialog.accept()
  })
  const publish = page.getByRole('button', { name: 'Publish', exact: true })

  await page.route('**/api/v1/templates/*', (route) => route.fulfill({ status: 500, json: {} }))
  await selectLayer(page, 'headline')
  await typeText(page, 'Published with one click')
  await publish.click()
  await expect(page.getByText('Not published, because your changes are not saved.')).toBeVisible()
  expect(publishes).toHaveLength(0)

  await page.unroute('**/api/v1/templates/*')
  const published = page.waitForResponse((response) => response.url().endsWith('/publish'))
  await publish.click()
  expect((await published).ok()).toBe(true)
  expect(questions).toHaveLength(2)
  expect(questions[1]).toContain('Your unsaved changes are saved first.')

  // Publish a second text. Then a revert loads the text of the first version.
  await selectLayer(page, 'headline')
  await typeText(page, 'The second version')
  await publish.click()
  await expect(page.getByText('Live v2')).toBeVisible()
  await page.getByRole('button', { name: 'History' }).click()
  const reverted = page.waitForResponse((response) => response.url().endsWith('/revert'))
  const loaded = page.waitForEvent('load')
  await page.getByRole('button', { name: 'Revert' }).click()
  expect((await reverted).ok()).toBe(true)
  await loaded
  await waitForVue(page)
  expect(await layerText(page, 'headline')).toBe('Published with one click')
})
