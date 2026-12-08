const GEOPORTAL_MODULE = 'modulGK'
const GEOPORTAL_SCALE = '1000s'

/**
 * @param {number} lat
 * @param {number} lng
 */
export function streetViewUrl(lat, lng) {
  return `https://www.google.com/maps/@?api=1&map_action=pano&viewpoint=${lat.toFixed(6)},${lng.toFixed(6)}`
}

/**
 * @param {number} lat
 * @param {number} lng
 */
export function geoportalUrl(lat, lng) {
  const latNum = Number(lat.toFixed(6))
  const lngNum = Number(lng.toFixed(6))
  const actions = JSON.stringify([
    {
      id: 'objShowIdentifyResult',
      params: { mapPoint: { x: lngNum, y: latNum } }
    }
  ])
  const params = new URLSearchParams({
    moduleId: GEOPORTAL_MODULE,
    mapview: `${latNum},${lngNum},${GEOPORTAL_SCALE}`,
    actions
  })
  return `https://mapy.geoportal.gov.pl/imapnext/imap/index.html?${params.toString()}`
}

/**
 * Updates the external map links under the address field with the given coordinates.
 * @param {number} lat
 * @param {number} lng
 */
export function updateMapLinks(lat, lng) {
  const numLat = Number(lat)
  const numLng = Number(lng)
  if (Number.isNaN(numLat) || Number.isNaN(numLng)) return

  const streetViewLink = /** @type {HTMLAnchorElement|null} */ (document.getElementById('mapLinkStreetView'))
  const geoportalLink = /** @type {HTMLAnchorElement|null} */ (document.getElementById('mapLinkGeoportal'))

  if (streetViewLink) streetViewLink.href = streetViewUrl(numLat, numLng)
  if (geoportalLink) geoportalLink.href = geoportalUrl(numLat, numLng)
}
