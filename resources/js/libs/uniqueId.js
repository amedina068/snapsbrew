// Returns an id with 128 random bits, for example "id-3f0c…". The editor finds
// a layer or a group by its id, so an id must never repeat.
// `crypto.randomUUID` does not exist on a plain http address, and a
// self-hosted app can have one. `crypto.getRandomValues` exists there.
export default prefix => {
  const bytes = crypto.getRandomValues(new Uint8Array(16))

  return `${prefix}-${Array.from(bytes, byte => byte.toString(16).padStart(2, '0')).join('')}`
}
