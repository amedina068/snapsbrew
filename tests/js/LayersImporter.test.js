import { describe, expect, it } from 'vitest'
import LayersImporter from '../../resources/js/LayersImporter'

const valueOf = (layer, name) => layer.properties.find(property => property.name === name)?.value
const countOf = (layer, name) => layer.properties.filter(property => property.name === name).length

describe('LayersImporter', () => {
  it('gives an external { key, properties } layer the full editor shape', () => {
    const [layer] = new LayersImporter([
      { key: 'hero', properties: [{ name: 'backgroundImage', value: 'https://example.com/a.png' }] },
    ]).import()

    expect(layer).toMatchObject({
      id: 'id-hero-0',
      key: 'hero',
      title: 'hero',
      type: 'image',
      visible: true,
      locked: false,
      groupId: null,
    })
    // An image layer must not get the default 'color' background. That
    // default hides the image behind a solid backgroundColor.
    expect(valueOf(layer, 'backgroundType')).toBe('image')
    expect(countOf(layer, 'backgroundColor')).toBe(0)
    expect(valueOf(layer, 'width')).toBe(50)
  })

  it('infers the type of each layer from the properties that it carries', () => {
    const types = new LayersImporter([
      { key: 'a', properties: [{ name: 'textContent', value: 'Hi' }] },
      { key: 'b', properties: [{ name: 'backgroundSvg', value: { design: 'x' } }] },
      { key: 'c', properties: [{ name: 'qrContent', value: 'https://example.com' }] },
      { key: 'd', properties: [{ name: 'barcodeFormat', value: 'EAN-13' }] },
      { key: 'e', properties: [] },
    ]).import().map(layer => layer.type)

    expect(types).toEqual(['text', 'svg', 'qr_code', 'barcode', 'empty'])
  })

  it('collapses a legacy { family } font object to a plain string', () => {
    const [layer] = new LayersImporter([
      { key: 'title', properties: [{ name: 'textContent', value: 'Hi' }, { name: 'fontFamily', value: { family: 'Open Sans' } }] },
    ]).import()

    expect(valueOf(layer, 'fontFamily')).toBe('Open Sans')
  })

  it('keeps the values that a layer already has and does not add duplicates', () => {
    const [layer] = new LayersImporter([
      {
        id: 'custom-id',
        key: 'box',
        title: 'Box',
        visible: false,
        properties: [
          { name: 'backgroundType', value: 'color' },
          { name: 'backgroundColor', value: '#ff0000' },
          { name: 'width', value: 320 },
        ],
      },
    ]).import()

    expect(layer.id).toBe('custom-id')
    expect(layer.visible).toBe(false)
    expect(valueOf(layer, 'backgroundColor')).toBe('#ff0000')
    expect(valueOf(layer, 'width')).toBe(320)
    expect(countOf(layer, 'width')).toBe(1)
    expect(countOf(layer, 'backgroundType')).toBe(1)
  })

  it('uses the QR defaults and adds no background to a QR layer', () => {
    const [layer] = new LayersImporter([
      { key: 'qr', properties: [{ name: 'qrContent', value: 'https://snapsbrew.test' }] },
    ]).import()

    expect(countOf(layer, 'backgroundType')).toBe(0)
    expect(valueOf(layer, 'width')).toBe(120)
    expect(valueOf(layer, 'qrContentType')).toBe('url')
    expect(valueOf(layer, 'qrContent')).toBe('https://snapsbrew.test')
  })

  it('returns no layers when the input is not a list', () => {
    expect(new LayersImporter(null).import()).toEqual([])
    expect(new LayersImporter({ key: 'x' }).import()).toEqual([])
  })

  it('gives a shadow that an older editor saved the names that the renderer reads', () => {
    const [layer] = new LayersImporter([
      { key: 'box', properties: [{ name: 'shadow-sm', value: { x: 0, y: 4, blur: 6, 'blur-sm': '20', spread: 1, color: '#000000' } }] },
    ]).import()

    expect(countOf(layer, 'shadow-sm')).toBe(0)
    expect(valueOf(layer, 'shadow')).toEqual({ x: 0, y: 4, blur: '20', spread: 1, color: '#000000' })
  })

  it('keeps the shadow that renders when a layer has both names', () => {
    const shadow = { x: 1, y: 1, blur: 1, spread: 1, color: '#ff0000' }
    const [layer] = new LayersImporter([
      { key: 'box', properties: [{ name: 'shadow', value: shadow }, { name: 'shadow-sm', value: { ...shadow, x: 9 } }] },
    ]).import()

    expect(countOf(layer, 'shadow-sm')).toBe(0)
    expect(valueOf(layer, 'shadow')).toEqual(shadow)
  })

  it('gives a new id to each layer that repeats an id, and changes nothing else', () => {
    const text = (id, value) => ({ id, key: value, properties: [{ name: 'textContent', value }] })
    const saved = [text('id-7', 'one'), text('id-8', 'two'), text('id-7', 'three'), text('id-7', 'four'), text(7, 'five'), text('7', 'six')]
    const unique = saved.map((layer, index) => ({ ...layer, id: `unique-${index}` }))

    const layers = new LayersImporter(saved).import()
    const ids = layers.map(layer => layer.id)
    const withoutId = ({ id, ...layer }) => layer

    expect(new Set(ids.map(String)).size).toBe(6)
    // The first layer with an id keeps it.
    expect([ids[0], ids[1], ids[4]]).toEqual(['id-7', 'id-8', 7])
    expect(layers.map(withoutId)).toEqual(new LayersImporter(unique).import().map(withoutId))
  })

  it('does not give a layer with no id the id of a saved layer', () => {
    const layers = new LayersImporter([
      { id: 'id-hero-1', key: 'box', properties: [] },
      { key: 'hero', properties: [] },
    ]).import()

    expect(layers[0].id).toBe('id-hero-1')
    expect(layers[1].id).not.toBe('id-hero-1')
  })

  it('keeps each saved key and gives a free key to a layer with no key', () => {
    const keys = new LayersImporter([
      { properties: [] },
      { key: 'layer_1', properties: [] },
      { key: 'price', properties: [] },
      { properties: [] },
      { key: 'layer_4', properties: [] },
    ]).import().map(layer => layer.key)

    expect(keys.filter((key, index) => [1, 2, 4].includes(index))).toEqual(['layer_1', 'price', 'layer_4'])
    expect(new Set(keys).size).toBe(5)
  })
})
