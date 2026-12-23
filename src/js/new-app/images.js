import ExifReader from 'exifreader'

import { setAddressByLatLng } from "../lib/geolocation";
import { setDateTime } from "./set-datetime";
import Api from '../lib/Api'
import isIOS from "../lib/isIOS"
import * as Sentry from "@sentry/browser";
import { error } from "../lib/toast";
import { updateRecydywa } from "./recydywa";
import { triggerVehicleInfoEnrichment } from "./vehicle-info";

// Matches the JPEG quality used by saveImgAndThumb in API.php (85);
// keeps a resized 1600px upload around ~1 MB.
// SYNC (3 places): API.php JPEG_QUALITY / MAX_IMAGE_DIM (server re-enforces them) and the mobile app,
// ../uprzejmiedonosze-pro/src/lib/resize.ts (EXPO_PUBLIC_PHOTO_MAX_WIDTH / _COMPRESS, currently 1600px / 0.85).
// If you change these, change the other repo and the Vision limits (VISION_MAX_PHOTO_BYTES in inc/config.php) too.
const JPEG_QUALITY = 0.85
const MAX_IMAGE_DIM = 1600

var uploadInProgress = 0;
// Which uploaded photos carried GPS coordinates in EXIF (see checkFile).
var contextHasGeo = false;
var carHasGeo = false;

/**
 * @param {File} file
 * @param {'contextImage' | 'carImage' | 'thirdImage'} id
 * @returns void
 */
export async function checkFile(file, id) {
  if (!file) return

  uploadStarted(id);
  if (!/^image\/(jpeg|png|heic|heif|webp)/i.test(file.type)) {
    return imageError(id, file.type
      ? `Nieobsługiwany format pliku (${file.type}). Wybierz zdjęcie JPEG, PNG lub HEIC.`
      : 'Nieobsługiwany format pliku. Wybierz zdjęcie JPEG, PNG lub HEIC.'
    );
  }

  let previewUrl = null
  try {
    const prepared = await prepareUploadBlob(file)
    previewUrl = prepared.previewUrl

    const previewElement = /** @type {HTMLImageElement} */ (document.getElementById(`${id}Preview`))
    if (previewElement) {
      previewElement.style.opacity = '0.3'
      previewElement.src = previewUrl
    }

    if (id === "contextImage") {
      // The main photo is also a valid location source (the car photo wins if it has GPS too).
      const [lat, lng] = readGeoDataFromExif(await ExifReader.load(file).catch(() => null))
      contextHasGeo = !!lat
      if (lat && !carHasGeo) setAddressByLatLng(lat, lng, "picture")
      await sendFile(prepared.blob, id, {}, previewUrl);
    } else if (id === "carImage") {
      const exif = await ExifReader.load(file)
      const [lat, lng] = readGeoDataFromExif(exif)
      let dateTime = getDateTimeFromExif(exif)

      dateTime = setDateTime(dateTime, !!dateTime)
      carHasGeo = !!lat
      if (lat) setAddressByLatLng(lat, lng, "picture")
      else if (!contextHasGeo) noGeoDataInImage()

      const plateImage = /** @type {HTMLImageElement} */ (document.getElementById("plateImage"))
      if (plateImage) {
        plateImage.src = ""
        plateImage.style.display = 'none'
      }
      await sendFile(prepared.blob, id, {
        dateTime,
        dtFromPicture: !!dateTime,
        latLng: `${lat},${lng}`
      }, previewUrl);
    } else {
      await sendFile(prepared.blob, id, {}, previewUrl);
    }
  } catch (err) {
    revokeObjectUrl(previewUrl)
    // The browser could not read the file from disk (deleted, moved, cloud-only,
    // permission revoked, camera still writing). Nothing we can fix: tell the user, skip Sentry.
    if (err?.name === 'NotReadableError' || err?.name === 'NotFoundError') {
      Sentry.addBreadcrumb({ category: 'image-read', level: 'warning', message: String(err) })
      return imageError(id, 'Nie udało się odczytać pliku ze zdjęciem. Sprawdź, czy plik nadal istnieje na urządzeniu (nie jest tylko w chmurze), i wybierz zdjęcie ponownie.')
    }
    imageError(id, err.message || String(err));
    if (err instanceof ImageDecodeError) {
      addFallbackBreadcrumb(err, { decoder: 'img', fileType: file.type })
    } else {
      Sentry.captureException(err, {
        extra: { fileType: file.type }
      });
    }
  }

}

/**
 * @param {'contextImage' | 'carImage' | 'thirdImage'} id
 */
function uploadStarted(id) {
  const section = document.querySelector(`.${id}Section`)
  if (section) {
    section.classList.remove("error")
    const img = section.querySelector('img')
    const loader = section.querySelector('.loader')
    if (img) img.style.display = 'none'
    if (loader) {
      loader.style.display = 'block'
      loader.classList.add("l")
    }
  }

  if (id == "carImage") {
    const recydywa = document.getElementById("recydywa")
    const plateId = document.getElementById("plateId")
    const plateBox = document.querySelector('.plate-box')

    if (recydywa) recydywa.style.display = 'none'
    if (plateId) plateId.className = ''
    if (plateBox) plateBox.style.display = 'none'
  }
  uploadInProgress++;
  checkUploadInProgress();
}

function uploadFinished() {
  uploadInProgress--;
  checkUploadInProgress();
}

function checkUploadInProgress() {
  const formSubmits = document.querySelectorAll(".js-new-app-submit")
  if (uploadInProgress <= 0) {
    uploadInProgress = 0;
    formSubmits.forEach(btn => btn.classList.remove("disabled"))
    return
  }
  formSubmits.forEach(btn => btn.classList.add("disabled"))
}

/**
 *
 * @param {'contextImage' | 'carImage' | 'thirdImage'} id
 * @param {string} errorMsg
 */
function imageError(id, errorMsg) {
  const section = document.querySelector(`.${id}Section`)
  const loader = document.querySelector(`.${id}Section .loader`)
  const preview = /** @type {HTMLImageElement} */ (document.getElementById(`${id}Preview`))

  if (loader) loader.style.display = 'none'
  if (section) section.classList.add("error")
  if (preview) {
    preview.src = '/img/fff-1.png'
    preview.style.opacity = '1'
    preview.style.display = 'block'
  }
  if (errorMsg) error(errorMsg)
  uploadFinished()
}

function readGeoDataFromExif(exif) {
  const lat = exif?.GPSLatitude?.description
  const lng = exif?.GPSLongitude?.description
  return [lat, lng]
}

function getDateTimeFromExif(exif) {
  const dateTime = exif.DateTimeOriginal || exif.CreateDate
    || exif.DateTimeDigitized || exif.DateCreated
    || exif.DateTimeCreated || exif.DigitalCreationDateTime
    || exif.DateTime
  return dateTime?.description
}

async function isHeicFile(file) {
  if (/hei(c|f)/i.test(file.type)) return true
  if (file.size < 12) return false
  const buf = await file.slice(4, 12).arrayBuffer()
  const brand = String.fromCharCode(...new Uint8Array(buf))
  return brand.startsWith('ftyp') && /hei[cfx]|mif1|msf1/.test(brand)
}

function revokeObjectUrl(url) {
  if (url?.startsWith('blob:')) URL.revokeObjectURL(url)
}

// API responses carry bare storage keys (e.g. "cdn2/123/abc,ca.jpg" - same
// string used as the S3 object key), not web-root-relative paths. Mirrors
// the asset_url Twig filter (src/inc/Twig.php) used for the server-rendered
// equivalents of these same images.
function assetUrl(path) {
  if (!path || /^(\/|https?:\/\/)/.test(path)) return path
  return '/' + path
}

// The browser could not decode the user's file (corrupt or unsupported). Expected
// user-side condition: the user gets a message, it is not reported to Sentry.
class ImageDecodeError extends Error {
  constructor() {
    super('Nie można wczytać zdjęcia')
    this.name = 'ImageDecodeError'
  }
}

function loadImage(src) {
  return new Promise((resolve, reject) => {
    const img = document.createElement('img')
    img.onload = () => resolve(img)
    img.onerror = () => reject(new ImageDecodeError())
    img.src = src
  })
}

// A failed native decode is expected (e.g. HEIC outside Safari) and has a fallback,
// so it only leaves a trace; checkFile reports the error if the fallback fails too.
/**
 * @param {any} err
 * @param {Record<string, unknown>} data
 */
function addFallbackBreadcrumb(err, data) {
  Sentry.addBreadcrumb({ category: 'image-decode', level: 'warning', message: String(err), data })
}

/**
 * Decodes fileOrBlob with EXIF orientation applied and passes the source to fn.
 * Prefers createImageBitmap, falling back to an <img> element (e.g. no bitmap
 * support, or a decode error). Always closes/revokes the decoded source.
 * @template T
 * @param {Blob} fileOrBlob
 * @param {(source: CanvasImageSource & { width: number, height: number }) => T | Promise<T>} fn
 * @param {Record<string, unknown>} [sentryExtra]
 * @returns {Promise<T>}
 */
async function withDecodedImage(fileOrBlob, fn, sentryExtra = {}) {
  if (typeof createImageBitmap === 'function') {
    try {
      const bitmap = await createImageBitmap(fileOrBlob, { imageOrientation: 'from-image' })
      try {
        return await fn(bitmap)
      } finally {
        bitmap.close()
      }
    } catch (err) {
      addFallbackBreadcrumb(err, { decoder: 'bitmap', ...sentryExtra })
    }
  }

  const url = URL.createObjectURL(fileOrBlob)
  try {
    const img = await loadImage(url)
    return await fn(img)
  } finally {
    revokeObjectUrl(url)
  }
}

async function getImageDimensions(fileOrBlob) {
  return withDecodedImage(
    fileOrBlob,
    source => ({ width: source.width, height: source.height }),
    { op: 'dimensions' }
  )
}

function fitsMaxDimensions(width, height) {
  return width <= MAX_IMAGE_DIM && height <= MAX_IMAGE_DIM
}

/**
 * Converts a HEIC file to a JPEG blob. The native path also returns the decoded
 * dimensions so the caller can skip a redundant decode; the heic-to fallback
 * reports null dimensions (caller resolves them separately).
 * @returns {Promise<{ blob: Blob, width: number|null, height: number|null }>}
 */
async function heicToJpegBlob(file) {
  if (typeof createImageBitmap === 'function') {
    try {
      const bitmap = await createImageBitmap(file, { imageOrientation: 'from-image' })
      const { width, height } = bitmap
      try {
        const canvas = document.createElement('canvas')
        canvas.width = width
        canvas.height = height
        const ctx = canvas.getContext('2d')
        if (!ctx) throw new Error('Canvas not supported')
        ctx.fillStyle = '#ffffff'
        ctx.fillRect(0, 0, width, height)
        ctx.drawImage(bitmap, 0, 0)
        const blob = await new Promise((resolve, reject) =>
          canvas.toBlob(b => b ? resolve(b) : reject(new Error('Conversion failed')), 'image/jpeg', JPEG_QUALITY)
        )
        return { blob, width, height }
      } finally {
        bitmap.close()
      }
    } catch (err) {
      addFallbackBreadcrumb(err, { heicDecoder: 'native' })
    }
  }

  const { heicTo } = await import('heic-to')
  const blob = await heicTo({ blob: file, type: 'image/jpeg', quality: JPEG_QUALITY })
  return { blob, width: null, height: null }
}

/** @returns {Promise<{ blob: Blob, previewUrl: string }>} */
async function prepareUploadBlob(file) {
  if (await isHeicFile(file)) {
    let { blob: jpegBlob, width, height } = await heicToJpegBlob(file)
    if (width == null) ({ width, height } = await getImageDimensions(jpegBlob))
    if (fitsMaxDimensions(width, height)) {
      return { blob: jpegBlob, previewUrl: URL.createObjectURL(jpegBlob) }
    }

    const blob = await resizeBlob(jpegBlob)
    return { blob, previewUrl: URL.createObjectURL(blob) }
  }

  // Always decode non-HEIC images through the canvas so EXIF orientation is
  // baked into the pixels — the server (GD) strips the EXIF tag on re-encode.
  const blob = await resizeBlob(file)
  return { blob, previewUrl: URL.createObjectURL(blob) }
}

async function resizeBlob(fileOrBlob) {
  return withDecodedImage(fileOrBlob, resizeSource, { op: 'resize' })
}

/** @param {CanvasImageSource & { width: number, height: number }} source */
function resizeSource(source) {
  const canvas = document.createElement("canvas");
  const context = canvas.getContext("2d");

  let canvasWidth = source.width;
  let canvasHeight = source.height;

  if (canvasWidth > canvasHeight) {
    if (canvasWidth > MAX_IMAGE_DIM) {
      canvasHeight *= MAX_IMAGE_DIM / canvasWidth;
      canvasWidth = MAX_IMAGE_DIM;
    }
  } else {
    if (canvasHeight > MAX_IMAGE_DIM) {
      canvasWidth *= MAX_IMAGE_DIM / canvasHeight;
      canvasHeight = MAX_IMAGE_DIM;
    }
  }

  canvas.width = canvasWidth;
  canvas.height = canvasHeight;

  context?.drawImage(
    source,
    0,
    0,
    canvasWidth,
    canvasHeight
  );
  return new Promise((resolve, reject) => {
    canvas.toBlob(
      blob => blob ? resolve(blob) : reject(new Error('Nie udało się przetworzyć zdjęcia')),
      'image/jpeg',
      JPEG_QUALITY
    )
  })
}

function noGeoDataInImage() {
  const addressHint = document.getElementById("addressHint")
  if (!addressHint) return

  const lokalizacja = /** @type {HTMLInputElement} */ (document.getElementById("lokalizacja"))
  if (lokalizacja) {
    lokalizacja.value = ""
    lokalizacja.placeholder = "(ustaw mapę na miejsce wykroczenia)"
  }

  let platform = "przeglądarka je usunęła"
  if (/Android/.test(navigator.userAgent))
    platform = "Android je usunął"
  if (isIOS())
    platform = "IOS je usunął"

  addressHint.innerHTML = `Twoje zdjęcie nie ma znaczników geolokacji LUB ${platform}. Być może musisz zgłaszać na komputerze.`
  addressHint.classList.add("hint")
}

/**
 * @param {*} vehicleBox {x, y, width, height} of box in which the car is located
 * @param {number} imageWidth real image file width
 * @param {number} imageHeight real image file height
 * @returns
 */
export function repositionCarImage(vehicleBox, imageWidth, imageHeight) {
  if (!vehicleBox.width) return

  const carImagePreview = /** @type {HTMLImageElement} */ (document.querySelector('img#carImagePreview'))
  if (!carImagePreview) return

  const trimBoxWidth = carImagePreview.offsetWidth // trim box width
  const trimBoxHeight = 200 // trim box height
  const ratio = trimBoxWidth / imageWidth // scaling factor of rendered image

  const middleOfCar = parseInt(vehicleBox.y) + parseInt(vehicleBox.height) / 2
  let offsetY = middleOfCar * ratio - trimBoxHeight / 2
  // don't move the image outside of the trim box
  if (offsetY > trimBoxHeight / 2)
    offsetY = trimBoxHeight / 2 - 5

  carImagePreview.style.objectPosition = `0% -${offsetY}px`
  carImagePreview.style.height = "100%"

  const plateBox = /** @type {HTMLElement} */ (document.querySelector('.plate-box'))
  if (plateBox) {
    plateBox.style.left = 100 * vehicleBox.x / imageWidth + '%'
    plateBox.style.width = 100 * vehicleBox.width / imageWidth + '%'
    plateBox.style.top = vehicleBox.y * ratio - offsetY + 'px'
    plateBox.style.height = vehicleBox.height * ratio + 'px'
    plateBox.style.border = '2px solid #e9c200'
    plateBox.style.display = 'block'
  }
}

/**
 * @param {Blob} fileData
 * @param {'contextImage' | 'carImage' | 'thirdImage'} id
 * @param {*} imageMetadata
 * @param {string|null} previewUrl
 */
async function sendFile(fileData, id, imageMetadata={}, previewUrl=null) {
  const appIdElement = /** @type {HTMLInputElement} */ (document.querySelector(".new-application #applicationId"))
  const appId = appIdElement?.value
  const data = new FormData()
  data.append('image', fileData, 'image.jpg')
  data.append('pictureType', id)

  if (id == "carImage") {
    imageMetadata.dateTime && data.append('dateTime', imageMetadata.dateTime)
    imageMetadata.dtFromPicture && data.append('dtFromPicture', 'true')
    imageMetadata.latLng && data.append('latLng', imageMetadata.latLng)
  }
  if (id == "thirdImage") {
    showThirdImage(true)
  }

  const plateImage = /** @type {HTMLImageElement} */ (document.getElementById("plateImage"))
  const plateHint = document.getElementById("plateHint")
  const plateId = /** @type {HTMLInputElement} */ (document.getElementById("plateId"))


  try {
    const api = new Api(`/api/app/${appId}/image`)
    const app = await api.postForm(data)
    if (app.carImage || app.contextImage || app.thirdImage) {
      const loader = document.querySelector(`.${id}Section .loader`)
      const preview = /** @type {HTMLImageElement} */ (document.getElementById(`${id}Preview`))

      if (loader) loader.classList.remove("l")
      if (preview) {
        preview.style.height = "100%"
        preview.style.opacity = "1"
        preview.src = assetUrl(app[id].thumb) + "?v=" + Math.random().toString()
      }
    }

    if (id == "carImage" && app.carInfo) {
      const plateBox = /** @type {HTMLElement} */ (document.querySelector('.plate-box'))
      if (plateBox) plateBox.style.border = 'none'

      if (app.carInfo.plateId) {
        if (plateId) plateId.value = app.carInfo.plateId
        repositionCarImage(app.carInfo.vehicleBox, app.carImage.width, app.carImage.height)
        updateRecydywa(appId)
        triggerVehicleInfoEnrichment(app.carInfo.plateId)
        if (plateHint) {
          plateHint.className = "hint"
          plateHint.textContent = "Sprawdź automatycznie pobrany numer rejestracyjny"
        }
      }
      if (app.carInfo.plateImage) {
        if (plateImage) {
          plateImage.src = assetUrl(app.carInfo.plateImage) + "?v=" + Math.random().toString()
          plateImage.style.display = 'block'
        }
      } else {
        if (plateImage) plateImage.style.display = 'none'
      }
    }
    uploadFinished()
  } catch (err) {
    imageError(id, err.toString())
  } finally {
    revokeObjectUrl(previewUrl)
  }
}

export async function removeFile(id) {
  const appIdElement = /** @type {HTMLInputElement} */ (document.querySelector(".new-application #applicationId"))
  const appId = appIdElement?.value
  const api = new Api(`/api/app/${appId}/image/${id}`)
  try {
    await api.delete()
    showThirdImage(false)
  } catch (err) {
    showThirdImage(true)
    imageError(id, err.toString())
  }
}

function showThirdImage(show) {
  const thirdImageSections = document.querySelectorAll(".thirdImageSection")
  const thirdImageButtons = document.querySelectorAll(".thirdImageSection.imageButton")

  if (show) {
    thirdImageSections.forEach(section => {
      /** @type {HTMLElement} */ (section).style.display = 'block'
    })
    thirdImageButtons.forEach(button => {
      /** @type {HTMLElement} */ (button).style.display = 'none'
    })
  } else {
    thirdImageSections.forEach(section => {
      /** @type {HTMLElement} */ (section).style.display = 'none'
    })
    thirdImageButtons.forEach(button => {
      /** @type {HTMLElement} */ (button).style.display = 'block'
    })
  }
}
