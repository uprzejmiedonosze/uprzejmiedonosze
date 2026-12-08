import mapboxgl from 'mapbox-gl'
import Api from './Api'
import { error } from "./toast"
import { updateMapLinks } from "./map-links"

let map // represents mapboxgl.Map
let stopAgresji = false
let lastNominatim = null
let smUnknown = false
let defaultPlaceholder = "(wskaż lokalizację na mapie)"

export function isSMUnknown() { return smUnknown }

export function initMaps(lastLocation, _stopAgresji) {
  stopAgresji = _stopAgresji ?? false
  const input = /** @type {HTMLInputElement} */ (document.getElementById("lokalizacja"))
  if (input) {
    input.className = "clock"
    defaultPlaceholder = input.placeholder || defaultPlaceholder
  }

  let center = [19.480311, 52.069321]
  if (lastLocation) {
    lastLocation = lastLocation.replace(/(\d+\.\d{6})\d+/g, '$1').split(",")
    if (lastLocation.length == 2 && !isNaN(lastLocation[0])) {
      center = lastLocation.reverse()
    }
  }

  const mapOptions = {
    container: 'locationPicker',
    center: center,
    zoom: 16,
    hash: false,
    language: 'pl',
    // maxBounds
    maxZoom: 17,
    minZoom: 6,
    scrollZoom: false,
    style: 'mapbox://styles/mapbox/outdoors-v12',
    cooperativeGestures: true,
    dragRotate: false
  }
  
  mapboxgl.accessToken = 'pk.eyJ1IjoidXByemVqbWllZG9ub3N6ZXQiLCJhIjoiY2xxc2VkbWU3NGthZzJrcnExOWxocGx3bSJ9.r1y7A6C--2S2psvKDJcpZw';
  try {
    map = new mapboxgl.Map(mapOptions)
  } catch(e) {
    error(e.getMessage())
  }
  

  map.addControl(new mapboxgl.NavigationControl({
    showCompass: false,
    showZoom: true,
    visualizePitch: true
  }), 'top-left')

  map.addControl(new mapboxgl.GeolocateControl({
    positionOptions: { enableHighAccuracy: true },
    trackUserLocation: false,
    showUserHeading: false
  }), 'top-left')

  map.dragRotate.disable()
  map.touchZoomRotate.disableRotation()

  updateMapLinks(center[1], center[0])

  if (input && (!input.value || input.value.trim().length == 0))
    setAddressByLatLng(center[1], center[0], 'init');
  else {
    // Drafts pre-filled with coordinates (e.g. created via MCP/API) already
    // show an address string, so the check above would skip the lookup — but
    // the recipient units and hint still need it. Keep the existing text.
    const stored = parseStoredAddress()
    if (stored) setAddressByLatLng(stored.lat, stored.lng, 'init-keep-text');
  }

  map.on('moveend', updateAddressDebounce)

  return map
}

// Coordinates already stored in the hidden #address JSON (server-side drafts
// carry them even when the display input is pre-filled).
function parseStoredAddress() {
  try {
    const raw = /** @type {HTMLInputElement} */ (document.getElementById("address"))?.value
    if (!raw) return null
    const stored = JSON.parse(raw)
    const lat = parseFloat(stored?.lat)
    const lng = parseFloat(stored?.lng)
    if (!isNaN(lat) && !isNaN(lng)) return { lat, lng }
  } catch (_e) { /* not JSON yet — fall through */ }
  return null
}

// Every map move reschedules the lookup for the latest center. Moves made
// while a previous lookup was still pending used to be dropped, so the stored
// lat/lng (and the preview map rendered from it) lagged behind the pin.
let timeout
function updateAddressDebounce() {
  const { lat, lng } = map.getCenter()
  updateMapLinks(lat, lng)
  clearTimeout(timeout);
  timeout = setTimeout(setAddressByLatLng.bind(this, lat, lng, 'map'), 1000);
}

// Incremented per lookup; responses from an older lookup are discarded so a
// slow request can't overwrite the address of a newer pin position.
let lookupSeq = 0

export function setAddressByLatLng(lat, lng, from) {
  updateMapLinks(lat, lng)
  geoLoading(from)
  const address = /** @type {HTMLInputElement} */ (document.getElementById("address"))

  if (from === "picture" && map)
    map.setCenter([lng, lat])

  if (address) address.value = JSON.stringify({})
  latLngToAddress(lat, lng, from)
}

function geoLoading(from) {
  const input = /** @type {HTMLInputElement} */ (document.getElementById("lokalizacja"))
  const formSubmits = document.querySelectorAll(".js-new-app-submit")

  if (input) {
    input.className = "clock"
  }

  formSubmits.forEach(btn => btn.classList.add("disabled"))
  
  if (input) {
    if (from == "picture") {
      input.placeholder = "(pobieram adres ze zdjęcia...)"
    } else {
      input.placeholder = "(pobieram adres z mapy...)"
    }
  }
}

const UNIT_FALLBACK_NAME = {
  sm: 'Straż miejska',
  sg: 'Straż gminna',
  sa: 'Policja'
}

function unitKind(unit) {
  const joined = (unit?.address ?? []).join(' ')
  if (/Straż\w* Miejsk\w*/i.test(joined)) return UNIT_FALLBACK_NAME.sm
  if (/Straż\w* Gminn\w*/i.test(joined)) return  UNIT_FALLBACK_NAME.sg
  return 'Policja'
}

function setUnitLabel(unit, name, hint, kind) {
  const nameEl = document.getElementById(`unit-${unit}-name`)
  const hintEl = document.getElementById(`unit-${unit}-hint`)
  if (nameEl) nameEl.textContent = kind ?? UNIT_FALLBACK_NAME[unit]
  if (hintEl) hintEl.innerHTML = (name ? name + ': ' : '') + (hint ?? '')
}

function clearUnitLabels() {
  setUnitLabel('sm', '', '', null)
  setUnitLabel('sa', '', '', null)
}

// Shows the actual unit name on both options; disables SM radio when no SM
// exists for this location and switches to Police automatically.
// fromGeo=true fires geo:smUpdate so on-load.js can re-evaluate radio state;
// omit it when called from setStopAgresji (user toggle) to avoid recursion.
function renderSM(fromGeo = false) {
  if (!lastNominatim) return
  smUnknown = !lastNominatim.sm?.email
  const smName = smUnknown ? '' : lastNominatim.sm.short
  const saName = lastNominatim.sa?.short ?? ''
  const city = lastNominatim.address?.city ?? ''
  const smHint = smUnknown
    ? `W miejscowości ${city} nie powołano SM`
    : (lastNominatim.sm?.hint ?? '')
  setUnitLabel('sm', smName, smHint, smUnknown ? null : unitKind(lastNominatim.sm))
  setUnitLabel('sa', saName, lastNominatim.sa?.hint ?? '', 'Policja')
  if (fromGeo) document.dispatchEvent(new CustomEvent('geo:smUpdate'))
}

// Lets the new-application form switch SM/Policja ad hoc without re-fetching
// the address (both variants are already present in the cached nominatim response).
export function setStopAgresji(value) {
  stopAgresji = value
  renderSM() // fromGeo=false: labels only, no geo:smUpdate
}

async function latLngToAddress(lat, lng, from) {
  const seq = ++lookupSeq
  const isStale = () => seq !== lookupSeq
  const addressHint = document.getElementById("addressHint")
  const address = /** @type {HTMLInputElement} */ (document.getElementById("address"))
  const input = /** @type {HTMLInputElement} */ (document.getElementById("lokalizacja"))

  if (addressHint) {
    addressHint.textContent = "Podaj adres lub wskaż go na mapie"
    addressHint.classList.remove("hint")
  }

  const geoError = () => {
    if (input) {
      input.className = "alert"
      input.placeholder = defaultPlaceholder
    }
    clearUnitLabels()
  }

  const geoSuccess = (addressData) => {
    if (address) address.value = JSON.stringify(addressData)
    if (input) {
      // 'init-keep-text' refreshes units/hints for pre-filled drafts without
      // clobbering the stored display address.
      if (from !== 'init-keep-text') input.value = addressData?.address || ''
      input.placeholder = defaultPlaceholder
      input.className = ""
      // Validity is about whether geocoding actually resolved a real address,
      // not about the displayed text — a caller-supplied display string (e.g.
      // from MCP) may legitimately omit the ", city" shape.
      if (!addressData?.address?.match(/.+,.+/)) {
        input.classList.add("error")
      }
    }
    if (from == "picture") {
      if (addressHint) addressHint.textContent = "Sprawdź automatycznie pobrany adres"
      if (input) input.classList.add("hint")
    }
    document.querySelectorAll(".js-new-app-submit").forEach(btn => btn.classList.remove("disabled"))
  }

  let addressData = {
    lat,
    lng
  }

  try {
    const mapbox = await getMapBox(lat, lng)
    if (isStale()) return
    addressData = {...addressData, ...mapbox.address}
    geoSuccess(addressData)
  } catch (_e) {
    if (isStale()) return
    geoError()
  }

  let nominatim = {}
  try {
    nominatim = await getNominatim(lat, lng)
    if (isStale()) return
    lastNominatim = nominatim
  } catch (_e) {
    if (isStale()) return
    lastNominatim = null
    smUnknown = false
    clearUnitLabels()
    document.dispatchEvent(new CustomEvent('geo:smUpdate'))
    return
  }

  addressData.address = addressData.address || nominatim.address.address
  addressData.city = addressData.city || nominatim.address.city
  addressData.voivodeship = addressData.voivodeship || nominatim.address?.voivodeship
  addressData.postcode = addressData.postcode || nominatim.address?.postcode
  addressData.municipality = nominatim.address?.municipality
  addressData.county = nominatim.address?.county
  addressData.district = nominatim.address?.district
  
  geoSuccess(addressData)

  renderSM(true) // fromGeo=true: also fires geo:smUpdate
}

async function getNominatim(lat, lng) {
  const api = new Api(`/api/geo/${lat},${lng}/n`, true)
  return await api.getJson()
}

async function getMapBox(lat, lng) {
  const api = new Api(`/api/geo/${lat},${lng}/m`, true)
  return await api.getJson()
}
