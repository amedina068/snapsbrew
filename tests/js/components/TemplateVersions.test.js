import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import mitt from 'mitt'
import { createStore } from 'vuex'
import TemplateActions from '../../../resources/js/components/TemplateActions.vue'
import TemplateVersions from '../../../resources/js/components/TemplateVersions.vue'

let calls
let saveStatus
let invalidLayers

// The two components of the editor topbar, with the real events between them.
const mountTopbar = isDirty => {
  const store = createStore({
    state: { templateId: 7, isDirty, layers: [], groups: [], layoutTitle: 'Card', layoutWidth: 10, layoutHeight: 10 },
    getters: { hasInvalidLayers: () => invalidLayers },
    mutations: { setDirty: (state, value) => state.isDirty = value },
  })

  return mount({ components: { TemplateActions, TemplateVersions }, template: '<div><TemplateVersions /><TemplateActions /></div>' }, {
    global: { plugins: [store] },
  })
}

const publish = async wrapper => {
  await wrapper.findAll('button').find(button => button.text() === 'Publish').trigger('click')
  await flushPromises()
}

beforeEach(() => {
  calls = []
  saveStatus = 200
  invalidLayers = false
  window.emitter = mitt()
  vi.stubGlobal('confirm', vi.fn(() => true))
  vi.stubGlobal('axios', {
    get: vi.fn().mockResolvedValue({ data: { data: [], published_version_id: null } }),
    patch: vi.fn(async () => {
      calls.push('save')
      if (saveStatus !== 200) throw { response: { status: saveStatus } }
    }),
    post: vi.fn(async () => { calls.push('publish') }),
  })
})

afterEach(() => {
  vi.unstubAllGlobals()
  delete window.emitter
})

describe('TemplateVersions', () => {
  it('saves the edits and then publishes', async () => {
    await publish(mountTopbar(true))

    expect(confirm.mock.calls[0][0]).toContain('Your unsaved changes are saved first.')
    expect(calls).toEqual(['save', 'publish'])
  })

  it('does not publish when the save fails', async () => {
    saveStatus = 500
    const wrapper = mountTopbar(true)
    await publish(wrapper)

    expect(calls).toEqual(['save'])
    expect(wrapper.text()).toContain('Not published, because your changes are not saved.')
    expect(wrapper.text()).toContain('The template is not saved.')
  })

  it('says why when a layer is not valid', async () => {
    invalidLayers = true
    const wrapper = mountTopbar(true)
    await publish(wrapper)

    expect(calls).toEqual([])
    expect(wrapper.get('[data-test="template-save-error"]').text()).toContain('a barcode value is invalid')
  })

  it('publishes with no save when there are no edits', async () => {
    await publish(mountTopbar(false))

    expect(confirm.mock.calls[0][0]).not.toContain('unsaved')
    expect(calls).toEqual(['publish'])
  })
})
