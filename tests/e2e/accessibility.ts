import AxeBuilder from '@axe-core/playwright'
import { expect, type Page } from '@playwright/test'

// The rules of WCAG 2.0, 2.1 and 2.2, level A and AA, and the best practices
// of axe. Do not switch off a rule. If a fault must stay, name it in
// `KnownFault` with its reason.
const tags = ['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'wcag22aa', 'best-practice']

// A desktop and a phone, and a desktop with a dark operating system. The app
// has one light theme, and it must not change with the operating system.
const views = [
  { width: 1280, colorScheme: 'light' },
  { width: 1280, colorScheme: 'dark' },
  { width: 390, colorScheme: 'light' },
] as const

// One fault that stays: the axe rule, the CSS selector of the element, and why.
export type KnownFault = { rule: string; target: string; reason: string }

// axe reads a wrong color during a transition. An endless animation does not
// count.
async function waitForAnimations(page: Page) {
  await page.waitForFunction(() =>
    document.getAnimations().every(
      (animation) =>
        animation.playState !== 'running' ||
        animation.effect?.getComputedTiming().endTime === Infinity,
    ),
  )
}

// Fails when axe finds a fault, or when the page scrolls to the side, in one
// of the views.
export async function expectAccessible(page: Page, known: KnownFault[] = []) {
  for (const { width, colorScheme } of views) {
    await page.emulateMedia({ colorScheme })
    await page.setViewportSize({ width, height: 844 })
    await waitForAnimations(page)

    const view = `${page.url()} at ${width} px, ${colorScheme}`

    // The legacy mode is faster on a long page. It does not read the frames
    // of another origin, and these pages have none.
    const { violations } = await new AxeBuilder({ page })
      .setLegacyMode(true)
      .withTags(tags)
      .analyze()

    const faults = violations.flatMap(({ id, help, nodes }) =>
      nodes.map((node) => ({ rule: id, help, target: node.target.join(' '), html: node.html })),
    )
    const unknown = faults.filter(
      (fault) => !known.some(({ rule, target }) => rule === fault.rule && target === fault.target),
    )

    expect.soft(unknown, `axe faults on ${view}`).toEqual([])

    const scrollWidth = await page.evaluate(() => document.documentElement.scrollWidth)
    expect.soft(scrollWidth, `side scroll on ${view}`).toBeLessThanOrEqual(width)
  }
}
