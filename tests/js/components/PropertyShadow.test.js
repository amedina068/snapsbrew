import { beforeEach, describe, expect, it } from 'vitest'
import { mount } from '@vue/test-utils'
import store from '../../../resources/js/store'
import PropertyShadow from '../../../resources/js/components/PropertyShadow.vue'
import SbEditorInput from '../../../resources/js/components/SbEditorInput.vue'
import SbEditorLabel from '../../../resources/js/components/SbEditorLabel.vue'

const initialState = JSON.parse(JSON.stringify(store.state))
const shadowOf = () => store.getters.property('box-1', 'shadow').value

beforeEach(() => {
  store.replaceState(JSON.parse(JSON.stringify(initialState)))
  store.commit('setLayers', [{
    id: 'box-1',
    type: 'empty',
    visible: true,
    properties: [{ name: 'shadow', value: { x: 0, y: 4, blur: 6, spread: 1, color: '#000000' } }],
  }])
  store.commit('selectLayer', 'box-1')
})

// LayerBuilder.php renders the property "shadow" with the key "blur". A
// different name saves with no error, and the image then has no shadow.
describe('PropertyShadow', () => {
  it('writes the blur to the key that the renderer reads, and undo restores it', async () => {
    const wrapper = mount(PropertyShadow, {
      global: { plugins: [store], components: { SbEditorInput, SbEditorLabel }, stubs: { ScColorPicker: true } },
    })

    await wrapper.get('#shadow_blur').setValue('20')
    expect(shadowOf()).toEqual({ x: 0, y: 4, blur: '20', spread: 1, color: '#000000' })

    store.dispatch('undo')
    expect(shadowOf().blur).toBe(6)
  })
})
