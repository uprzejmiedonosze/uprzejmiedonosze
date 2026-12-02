import { initializeApp } from "firebase/app";
import { getAuth, GoogleAuthProvider, signInWithCredential, connectAuthEmulator } from "firebase/auth";

import { getUserKey } from './lib/userKey';
import Api from './lib/Api'
import { getFirebaseConfig, getClientId } from './lib/firebaseConfig'

addEventListener("load", initOneTap);

let firebaseAuth = null;

function getFirebaseAuth() {
    if (!firebaseAuth) {
        firebaseAuth = getAuth(initializeApp(getFirebaseConfig()))
        if (document.location.hostname === 'localhost' || document.location.hostname === '127.0.0.1') {
            connectAuthEmulator(firebaseAuth, "http://127.0.0.1:9099", { disableWarnings: true });
        }
    }
    return firebaseAuth
}

function initOneTap() {
    if (!window.google?.accounts?.id) return;

    window.google.accounts.id.initialize({
        client_id: getClientId(),
        callback: handleCredentialResponse,
        auto_select: false,
        cancel_on_tap_outside: true,
        use_fedcm_for_prompt: true
    });
    window.google.accounts.id.prompt();
}

async function handleCredentialResponse(googleResponse) {
    try {
        const credential = GoogleAuthProvider.credential(googleResponse.credential);
        const userCredential = await signInWithCredential(getFirebaseAuth(), credential);
        const accessToken = await userCredential.user.getIdToken();
        const headers = { "Authorization": `Bearer ${accessToken}` };
        // W1: klucz użytkownika z Firestore; bez niego sesja ruszy, a serwer odeśle po klucz (login-ok.html)
        const userKey = await getUserKey(userCredential.user).catch((e) => { console.warn('Klucz użytkownika niedostępny:', e); return null; });
        if (userKey) headers['X-UD-Key'] = userKey;
        const api = new Api('/api/verify-token');
        await api.post(null, headers);
        redirectAfterLogin();
    } catch (error) {
        console.error('Google One Tap sign-in failed', error);
    }
}

function redirectAfterLogin() {
    if (window.location.pathname.startsWith('/app')) {
        window.location.reload();
    } else {
        window.location.assign('/app');
    }
}
