import * as Sentry from "@sentry/browser"
import { initMaps } from "./lib/geolocation";
import { initHandlers } from "./new-app/on-load";
import { removeFile, repositionCarImage } from "./new-app/images";
import { updateRecydywa } from "./new-app/recydywa";
import { hideSuggestion, initSuggestion } from "./new-app/recydywa-suggestion";
import { initVehicleInfoEnrichment } from "./new-app/vehicle-info";

const currentScript = document.currentScript;

document.addEventListener("DOMContentLoaded", () => {
  if (!document.querySelector(".new-application")) return;

  const map = initMaps(currentScript?.getAttribute("last-location"), currentScript?.getAttribute("stop-agresji"))
  initHandlers(map)
  initVehicleInfoEnrichment();

  document.querySelector('.button.remove')?.addEventListener('click', function () {
    removeFile('thirdImage')
  })

  if (currentScript?.getAttribute("data-vehiclebox-x")) {
    const vehicleBox = {
      x: currentScript.getAttribute("data-vehiclebox-x"),
      y: currentScript.getAttribute("data-vehiclebox-y"),
      width: currentScript.getAttribute("data-vehiclebox-width"),
      height: currentScript.getAttribute("data-vehiclebox-height")
    }
    const imageWidthAttr = currentScript?.getAttribute("data-image-width")
    const imageWidth = imageWidthAttr ? parseInt(imageWidthAttr) : 0
    const imageHeightAttr = currentScript?.getAttribute("data-image-height")
    const imageHeight = imageHeightAttr ? parseInt(imageHeightAttr) : 0
    repositionCarImage(vehicleBox, imageWidth, imageHeight)
  }
  
  const appIdElement = /** @type {HTMLInputElement} */ (document.querySelector(".new-application #applicationId"))
  const appId = appIdElement?.value?.toString()

  Sentry.setTag("appId", appId);

  initSuggestion();
  // numer poprawiony ręcznie: stara sugestia znika od razu, ramka przelicza się dla nowego numeru
  document.getElementById("plateId")?.addEventListener("change", (event) => {
    hideSuggestion()
    updateRecydywa(appId, /** @type {HTMLInputElement} */ (event.target).value)
  })

  const plateIdElement = /** @type {HTMLInputElement} */ (document.getElementById("plateId"))
  const plateId = plateIdElement?.value
  if (plateId) {
    updateRecydywa(appId);
  }

  _paq.push(['trackEvent', 'Application', 'new-app', appId]);
});
