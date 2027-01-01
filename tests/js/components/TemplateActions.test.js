import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import { createStore } from 'vuex'
import TemplateActions from '../../../resources/js/components/TemplateActions.vue'

const saveWith = async patch => {
  vi.stubGlobal('axios', { patch })
  const store = createStore({
    state: { invalid: false, templateId: 7, isDirty: true, layers: [], groups: [], layoutTitle: 'Card', layoutWidth: 10, layoutHeight: 10 },
    getters: { hasInvalidLayers: state => state.invalid },
    mutations: { setDirty: (state, value) => state.isDirty = value },
  })
  const wrapper = mount(TemplateActions, { global: { plugins: [store] } })
  await wrapper.find('button').trigger('click')
  await flushPromises()

  return wrapper
}

const failure = status => ({ response: { status, data: { message: 'x' } } })

beforeEach(() => {
  window.emitter = { on: vi.fn(), off: vi.fn(), emit: vi.fn() }
})

afterEach(() => {
  vi.unstubAllGlobals()
  delete window.emitter
})

describe('TemplateActions', () => {
  it.each([401, 419])('asks to sign in when the save gets a %i', async status => {
    const wrapper = await saveWith(vi.fn().mockRejectedValue(failure(status)))

    expect(wrapper.get('[role="alert"]').text()).toContain('Your session ended')
    expect(wrapper.get('[role="alert"] a').attributes('href')).toBe('/login')
  })

  it('removes the message after a new save', async () => {
    const wrapper = await saveWith(vi.fn().mockRejectedValueOnce(failure(419)).mockResolvedValue({}))
    await wrapper.find('button').trigger('click')
    await flushPromises()

    expect(wrapper.find('[role="alert"]').exists()).toBe(false)
  })

  it('has no link to sign in for another error', async () => {
    const wrapper = await saveWith(vi.fn().mockRejectedValue(failure(500)))

    expect(wrapper.get('[role="alert"]').text()).toBe('The template is not saved. Try again.')
    expect(wrapper.find('[role="alert"] a').exists()).toBe(false)
  })

  it('has no link to sign in when a layer is invalid after the session ended', async () => {
    const wrapper = await saveWith(vi.fn().mockRejectedValue(failure(419)))
    wrapper.vm.$store.state.invalid = true
    window.emitter.on.mock.calls.find(([name]) => name === 'editor:request-save')?.[1]()
    await flushPromises()

    expect(wrapper.get('[role="alert"]').text()).toBe('Fix the highlighted layer before saving (a barcode value is invalid).')
    expect(wrapper.find('[role="alert"] a').exists()).toBe(false)
  })
})
