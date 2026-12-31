import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { mount } from '@vue/test-utils'
import store from '../../../resources/js/store'
import AddLayerActions from '../../../resources/js/components/AddLayerActions.vue'
import LayerBlock from '../../../resources/js/components/LayerBlock.vue'
import LayerGroups from '../../../resources/js/components/LayerGroups.vue'
import LayoutLayerItem from '../../../resources/js/components/LayoutLayerItem.vue'

const initialState = JSON.parse(JSON.stringify(store.state))
const mountWithStore = (component, props = {}) => mount(component, { props, global: { plugins: [store] } })
const ids = items => items.map(item => item.id)

// The id came from Math.random(), with 1000 possible values. A fixed value
// makes each repetition certain, so these tests do not depend on luck.
beforeEach(() => {
  vi.spyOn(Math, 'random').mockReturnValue(0.5)
  store.replaceState(JSON.parse(JSON.stringify(initialState)))
})
afterEach(() => vi.restoreAllMocks())

const addTextLayer = async () => {
  const menu = mountWithStore(AddLayerActions)
  await menu.get('button').trigger('click')
  await menu.findAll('button').find(button => button.text().includes('Text layer')).trigger('click')
}

const expectUnique = values => expect(new Set(values).size).toBe(values.length)

describe('ids of the editor', () => {
  it('gives each new layer its own id', async () => {
    await addTextLayer()
    await addTextLayer()

    expect(store.state.layers).toHaveLength(2)
    expectUnique(ids(store.state.layers))
  })

  it('gives each copy its own id, from the canvas and from the list', async () => {
    await addTextLayer()
    const [layer] = store.state.layers

    await mountWithStore(LayerBlock, { layer }).get('[aria-label="Duplicate layer"]').trigger('click')
    await mountWithStore(LayoutLayerItem, { layer }).get('[title="Duplicate layer"]').trigger('click')

    expect(store.state.layers).toHaveLength(3)
    expectUnique(ids(store.state.layers))
  })

  it('does not use the id of a removed layer again, so undo cannot change the new layer', async () => {
    await addTextLayer()
    const [removed] = store.state.layers
    store.commit('setLayers', [])
    await addTextLayer()

    expect(store.state.layers[0].id).not.toBe(removed.id)
  })

  it('gives each new group its own id', async () => {
    await addTextLayer()
    const groups = mountWithStore(LayerGroups)
    const add = groups.findAll('button').find(button => /group/i.test(button.text() + (button.attributes('title') ?? '')))
    await add.trigger('click')
    await add.trigger('click')

    expect(store.state.groups).toHaveLength(2)
    expectUnique(ids(store.state.groups))
  })
})

const keys = () => store.state.layers.map(layer => layer.key)
const removeFirstLayer = () => store.commit('setLayers', store.state.layers.slice(1))

// ValidLayers.php refuses a save when two layers have the same key.
describe('keys of the editor', () => {
  it('gives a new layer a free key after the person removes a layer', async () => {
    await addTextLayer()
    await addTextLayer()
    await addTextLayer()
    removeFirstLayer()
    await addTextLayer()

    expect(keys()).toEqual(['layer_2', 'layer_3', 'layer_4'])
  })

  it('gives each copy a free key, from the canvas and from the list', async () => {
    await addTextLayer()
    await addTextLayer()
    await addTextLayer()
    removeFirstLayer()
    const [layer] = store.state.layers
    store.commit('selectLayer', layer.id)

    await mountWithStore(LayerBlock, { layer }).get('[aria-label="Duplicate layer"]').trigger('click')
    await mountWithStore(LayoutLayerItem, { layer }).get('[title="Duplicate layer"]').trigger('click')

    expect(keys()).toEqual(['layer_2', 'layer_3', 'layer_4', 'layer_5'])
  })
})
