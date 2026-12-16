import * as firebaseui from 'firebaseui';
import { EmailAuthProvider, GoogleAuthProvider, connectAuthEmulator, getAuth, onAuthStateChanged, signInWithCustomToken } from "firebase/auth";
import { conditionalAvailable, isCancelled, loginWithPasskey, supported as passkeySupported } from './lib/webauthn'
import { getClientId, getFirebaseConfig } from './lib/firebaseConfig'
import Api from './lib/Api'
import { getUserKey } from './lib/userKey'
import { initializeApp } from "firebase/app";
import { localPath } from './lib/localPath'

const currentScript = document.currentScript;
addEventListener("load", () => initLogin(currentScript));

let firebaseAuth = null;

// Aborts the in-flight conditional-UI (autofill) passkey request whenever a
// competing sign-in starts (the explicit button, or firebaseui itself) —
// only one navigator.credentials.get() can be pending at a time.
let conditionalAbort = null;

function getFirebaseAuth() {
    if(!firebaseAuth) {
        firebaseAuth = getAuth(initializeApp(getFirebaseConfig()))
        if (document.location.hostname === 'localhost' || document.location.hostname === '127.0.0.1') {
            connectAuthEmulator(firebaseAuth, "http://127.0.0.1:9099", { disableWarnings: true });
        }
    }
    return firebaseAuth
}

function initLogin(currentScript) {
    // jedyne miejsce, w którym `next` wchodzi do JS – dalej idzie już sprawdzona, niezakodowana ścieżka
    const signInSuccessUrl = localPath(currentScript?.getAttribute("signInSuccessUrl"), '/app/list');

    if (currentScript?.getAttribute("login-redirect")) {
        finishLogin(signInSuccessUrl)
        return
    }

    if (currentScript?.getAttribute("logout")) {
        doLogout()
        return
    }

    if (currentScript?.getAttribute("login")) {
        doLogin(signInSuccessUrl)
        initPasskeyLogin(signInSuccessUrl)
    }
}

function doLogout() {
    getFirebaseAuth().signOut();
    window.location.replace('/');
}

function doLogin(signInSuccessUrl) {
    const emailAuthProvider = {
        provider: EmailAuthProvider.PROVIDER_ID,
        signInMethod: EmailAuthProvider.EMAIL_LINK_SIGN_IN_METHOD,
        forceSameDevice: false,
        disableSignUp: {
            status: false
        }
    }
    const googleAuthProvider = {
        provider: GoogleAuthProvider.PROVIDER_ID,
        clientId: getClientId()
    }

    const signInOptions = [googleAuthProvider, emailAuthProvider]

    var uiConfig = {
        'signInSuccessUrl': `/login-ok.html?next=${encodeURIComponent(signInSuccessUrl)}`,
        'callbacks': {
            'signInSuccessWithAuthResult': function () {
                conditionalAbort?.abort()
                if (window.opener) {
                    window.close();
                    return false;
                }
                return true;
            }
        },
        'signInOptions': signInOptions,
        'tosUrl': '/regulamin.html',
        'privacyPolicyUrl': '/polityka-prywatnosci.html',
        'credentialHelper': firebaseui.auth.CredentialHelper.NONE,
        'adminRestrictedOperation': { status: false },
        'signInFlow': 'popup'
    };
    // firebaseui trzyma instancje w globalnym rejestrze – drugie `new AuthUI` (np. ponowne `load`
    // po powrocie z bfcache) rzuca „An AuthUI instance already exists”, więc używamy istniejącej.
    const ui = firebaseui.auth.AuthUI.getInstance() || new firebaseui.auth.AuthUI(getFirebaseAuth());
    ui.start('#firebaseui-auth-container', uiConfig);

    // firebaseui renders its own email input asynchronously and re-renders it
    // on every screen change, so we can't just grab it once. Watch for it and
    // mark it for passkey autofill (autocomplete="webauthn") each time it
    // (re)appears.
    const container = document.getElementById('firebaseui-auth-container')
    if (container) {
        new MutationObserver(() => {
            const emailInput = container.querySelector('input[type=email], input[name=email]')
            if (emailInput && !emailInput.autocomplete?.includes('webauthn')) {
                emailInput.autocomplete = 'username webauthn'
            }
        }).observe(container, { childList: true, subtree: true })
    }
}

function setError(error) {
    if (typeof error === "object") {
        if (error.message)
            error = error.message
        else error = JSON.stringify(error);
    }
    const errorElement = document.querySelector("p.error");
    if (errorElement) errorElement.textContent = error;

    const footerElement = document.querySelector("footer h4");
    if (footerElement) footerElement.textContent = "błąd logowania";
}

/** Klucz użytkownika z Firestore (W1); bez niego logujemy dalej – serwer powie, czy był potrzebny. */
async function userKeyFor(user) {
    try {
        return await getUserKey(user)
    } catch (error) {
        console.warn('Klucz użytkownika niedostępny:', error)
        return null
    }
}

/** Shared tail of every login method: Firebase user -> ID token + user key -> session -> redirect. */
async function postIdToken(user, signInSuccessUrl) {
    const idToken = await user.getIdToken()
    const userKey = await userKeyFor(user)
    const api = new Api('/api/verify-token')
    const headers = { "Authorization": `Bearer ${idToken}` }
    if (userKey) headers['X-UD-Key'] = userKey
    const session = await api.post(null, headers)
    if (session?.keyRequired) {
        throw new Error('Nie udało się pobrać klucza szyfrowania Twoich danych. Odśwież stronę albo zaloguj się ponownie.')
    }
    window.location.replace(signInSuccessUrl)
}

function finishLogin(signInSuccessUrl) {
    onAuthStateChanged(getFirebaseAuth(), async (user) => {
        // login-ok.html służy też do odświeżenia klucza w starej sesji (UserKeyMiddleware) – bez sesji
        // Firebase w przeglądarce trzeba się zalogować
        if (!user) {
            window.location.replace(`/login.html?next=${encodeURIComponent(signInSuccessUrl)}`)
            return
        }
        try {
            await postIdToken(user, signInSuccessUrl)
        } catch(error) {
            setError(error)
        }
    }, function (error) {
        setError(error);
    });
};

async function doPasskeyLogin(signInSuccessUrl, { mediation, signal } = {}) {
    const customToken = await loginWithPasskey({ mediation, signal })
    const credential = await signInWithCustomToken(getFirebaseAuth(), customToken)
    await postIdToken(credential.user, signInSuccessUrl)
}

function initPasskeyLogin(signInSuccessUrl) {
    if (!passkeySupported()) return

    const wrapper = document.getElementById('passkey-login')
    const button = document.getElementById('passkey-login-button')
    if (wrapper) wrapper.hidden = false

    button?.addEventListener('click', () => {
        conditionalAbort?.abort()
        doPasskeyLogin(signInSuccessUrl).catch((error) => {
            // A cancelled/dismissed picker is not an error worth showing.
            if (isCancelled(error)) return
            setError(error)
        })
    })

    conditionalAvailable().then((available) => {
        if (!available) return
        conditionalAbort = new AbortController()
        doPasskeyLogin(signInSuccessUrl, { mediation: 'conditional', signal: conditionalAbort.signal })
            .catch((error) => {
                if (isCancelled(error)) return
                setError(error)
            })

        // firebaseui doesn't render an email input until the user picks
        // "email" as a sign-in method — too late for the browser to show a
        // conditional-UI passkey suggestion on page load. Focusing this
        // dedicated (visually hidden) proxy input is what makes the native
        // suggestion pop up automatically, without any click.
        document.getElementById('passkey-conditional-input')?.focus()
    })
}
