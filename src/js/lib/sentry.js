import * as Sentry from "@sentry/browser"

if (!window.location.hostname.includes('staging')) {
  const currentScript = document.currentScript
  Sentry.init({
    release: currentScript?.getAttribute("sentry-release") || undefined,
    dsn: "https://66b5f54d37b1474daf0d95059e69c0b2@o929176.ingest.us.sentry.io/5878019",
    tracesSampleRate: 0.1,
    integrations: [
      Sentry.replayIntegration(),
    ],
    replaysSessionSampleRate: 0.1,
    replaysOnErrorSampleRate: 1.0,
    environment: window.location.hostname,
    ignoreErrors: [
      // Firebase Auth SDK internal assertion raised from firebaseui's popup flow when the popup
      // is closed/superseded; the user can simply retry, nothing to act on in our code.
      /INTERNAL ASSERTION FAILED: Pending promise was never set/,
      // Thrown by scripts injected into in-app browsers/WebViews, not by our code
      /Object Not Found Matching Id:\d+, MethodName:\w+, ParamCount:\d+/i,
    ],
    denyUrls: [
      /pagead\/js/i, // Google Adsense
      /graph\.facebook\.com/i, // Facebook flakiness
      /connect\.facebook\.net\/en_US\/all\.js/i, // Facebook blocked
      /(accounts\.google\.com)?\/gsi\/(client|style)/i, // Google One Tap (frame filename may lack the host)
      /eatdifferent\.com\.woopra-ns\.com/i, // Woopra flakiness
      /static\.woopra\.com\/js\/woopra\.js/i, // Woopra flakiness
      /extensions\//i, // Chrome extensions
      /^chrome:\/\//i,
      /127\.0\.0\.1:4001\/isrunning/i,  // Cacaoweb
      /webappstoolbarba\.texthelp\.com\//i,
      /metrics\.itunes\.apple\.com\.edgesuite\.net\//i
    ]
  });

  Sentry.setTag("environment", window.location.hostname);
  const userNumber = currentScript?.getAttribute("user-number") ?? 0
  Sentry.setTag("userNumber", userNumber)

}
