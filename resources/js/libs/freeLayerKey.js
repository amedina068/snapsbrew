// Returns the first free key from "layer_<start>" up. The server refuses a save
// when two layers have the same key (ValidLayers.php). The API finds a layer by
// its key, so this function never changes the key of an existing layer.
export default (layers, start = layers.length + 1) => {
  const used = new Set(layers.map(layer => layer.key))
  let number = start
  while (used.has(`layer_${number}`)) {
    number++
  }

  return `layer_${number}`
}
