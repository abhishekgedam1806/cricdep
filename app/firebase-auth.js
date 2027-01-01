import { initializeApp } from 'https://www.gstatic.com/firebasejs/13.5.1/firebase-app.js';
import { getAuth, onAuthStateChanged, setPersistence, browserLocalPersistence, signInWithEmailAndPassword, createUserWithEmailAndPassword, signInWithPopup, GoogleAuthProvider, sendPasswordResetEmail, sendEmailVerification, updateProfile, signInWithPhoneNumber, linkWithPhoneNumber, RecaptchaVerifier, signOut } from 'https://www.gstatic.com/firebasejs/13.5.1/firebase-auth.js';
import { getFirestore, doc, getDoc, setDoc, serverTimestamp } from 'https://www.gstatic.com/firebasejs/13.5.1/firebase-firestore.js';

const appConfig = await fetch('app/firebase-config.json', { cache: 'no-store' }).then(response => {
    if (!response.ok) throw new Error('Firebase project configuration could not be loaded.');
    return response.json();
});

const firebaseApp = initializeApp(appConfig);
const auth = getAuth(firebaseApp);
const db = getFirestore(firebaseApp);
await setPersistence(auth, browserLocalPersistence);

let loginConfirmation = null;
let signupConfirmation = null;
let loginVerifier = null;
let signupVerifier = null;
let pendingSignup = false;
let appSessionBusy = false;
let authInitialUser = null;

function normalizeIndianMobile(value) {
    const digits = String(value || '').replace(/\D/g, '');
    const tenDigits = digits.startsWith('91') && digits.length === 12 ? digits.slice(2) : digits;
    if (!/^[6-9]\d{9}$/.test(tenDigits)) throw new Error('Enter a valid 10-digit Indian mobile number.');
    return '+91' + tenDigits;
}

function getVerifier(containerId) {
    const isSignup = containerId === 'firebase-signup-recaptcha-container';
    const current = isSignup ? signupVerifier : loginVerifier;
    if (current) {
        try { current.clear(); } catch (_) {}
    }
    const verifier = new RecaptchaVerifier(auth, containerId, { size: 'normal' });
    if (isSignup) signupVerifier = verifier;
    else loginVerifier = verifier;
    return verifier;
}

async function postAppSession(profile = {}) {
    const user = auth.currentUser;
    if (!user) throw new Error('Sign in to continue.');
    const idToken = await user.getIdToken(true);
    const response = await fetch('app/auth.php?action=firebase_session', {
        method: 'POST',
        credentials: 'same-origin',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({
            idToken,
            displayName: profile.name || user.displayName || '',
            city: profile.city || '',
            state: profile.state || '',
            country: profile.country || '',
            dob: profile.dob || '',
            cricket_role: profile.cricket_role || '',
            batting_style: profile.batting_style || '',
            bowling_style: profile.bowling_style || '',
            jersey_number: profile.jersey_number || '',
            favorite_shot: profile.favorite_shot || '',
            privacy_profile: profile.privacy_profile || '',
            profile_image: profile.profile_image || '',
            legacySession: profile.legacySession === true
        })
    });
    const result = await response.json().catch(() => ({}));
    if (!response.ok || result.status !== 'success') throw new Error(result.message || 'Could not connect this Firebase account to CricketDep.');
    return result;
}

async function saveFirestoreProfiles(profile = {}) {
    const user = auth.currentUser;
    if (!user) return;
    const privateRef = doc(db, 'users_private', user.uid);
    const publicRef = doc(db, 'users_public', user.uid);
    const [privateSnapshot, publicSnapshot] = await Promise.all([getDoc(privateRef), getDoc(publicRef)]);
    const createdAt = serverTimestamp();
    const common = {
        uid: user.uid,
        displayName: profile.name || user.displayName || 'CricketDep user',
        updatedAt: serverTimestamp()
    };
    const privateProfile = { ...common };
    if (!privateSnapshot.exists()) privateProfile.createdAt = createdAt;
    const email = user.email || '';
    const phoneNumber = user.phoneNumber || '';
    if (email) privateProfile.email = email;
    if (phoneNumber) privateProfile.phoneNumber = phoneNumber;
    if (profile.country) privateProfile.country = profile.country;
    if (profile.state) privateProfile.state = profile.state;
    if (profile.city) privateProfile.city = profile.city;

    const publicProfile = { ...common };
    if (!publicSnapshot.exists()) publicProfile.createdAt = createdAt;
    if (user.photoURL) publicProfile.photoURL = user.photoURL;
    if (profile.city) publicProfile.city = profile.city;

    await Promise.all([
        setDoc(privateRef, privateProfile, { merge: true }),
        setDoc(publicRef, publicProfile, { merge: true })
    ]);
}

async function completeAppSession(profile = {}) {
    appSessionBusy = true;
    try {
        const result = await postAppSession(profile);
        if (!result.profileRequired && !result.mfaRequired) {
            try { await saveFirestoreProfiles({
                ...profile,
                name: profile.name || result.user?.name || '',
                country: profile.country || result.user?.country || '',
                state: profile.state || result.user?.state || '',
                city: profile.city || result.user?.city || ''
            }); }
            catch (error) {
                console.error('Firebase profile sync failed:', error);
                result.profileSyncWarning = 'Your sign-in worked, but Firebase profile details could not sync yet.';
            }
        }
        return result;
    } finally {
        appSessionBusy = false;
    }
}

function getAuthError(error) {
    const code = String(error?.code || '');
    const messages = {
        'auth/invalid-credential': 'Email or password is incorrect.',
        'auth/user-not-found': 'No Firebase account exists for this email. Create an account or contact support to migrate an older account.',
        'auth/email-already-in-use': 'This email already has an account. Sign in instead.',
        'auth/weak-password': 'Use a stronger password with at least 12 characters.',
        'auth/too-many-requests': 'Too many attempts. Wait a little and try again.',
        'auth/operation-not-allowed': 'This sign-in method is not enabled in Firebase yet.',
        'auth/unauthorized-domain': 'This website address is not authorized in Firebase Authentication settings.',
        'auth/popup-closed-by-user': 'Google sign-in was cancelled.',
        'auth/billing-not-enabled': 'Firebase Phone Authentication needs billing enabled before it can send real SMS codes.',
        'auth/captcha-check-failed': 'reCAPTCHA verification failed. Refresh the page and try again.'
    };
    const wrapped = new Error(messages[code] || error?.message || 'Firebase sign-in failed.');
    wrapped.authCode = code;
    return wrapped;
}

const firebaseAuth = {
    currentUser: () => auth.currentUser,
    async signInEmail(email, password) {
        try {
            const credential = await signInWithEmailAndPassword(auth, String(email || '').trim(), password);
            if (credential.user.email && !credential.user.emailVerified) {
                await sendEmailVerification(credential.user, { url: window.location.origin + '/?v=login' });
                throw new Error('Please verify your email. A new verification link has been sent.');
            }
            return credential.user;
        } catch (error) { throw getAuthError(error); }
    },
    async createEmailAccount(name, email, password) {
        pendingSignup = true;
        try {
            const credential = await createUserWithEmailAndPassword(auth, String(email || '').trim(), password);
            await updateProfile(credential.user, { displayName: name.trim() });
            await sendEmailVerification(credential.user, { url: window.location.origin + '/?v=login' });
            return credential.user;
        } catch (error) { throw getAuthError(error); }
    },
    async migrateLegacyEmailAccount(name, email, password) {
        pendingSignup = true;
        try {
            const credential = await createUserWithEmailAndPassword(auth, String(email || '').trim(), password);
            await updateProfile(credential.user, { displayName: String(name || '').trim() });
            return credential.user;
        } catch (error) { throw getAuthError(error); }
    },
    async resendVerification() {
        if (!auth.currentUser) throw new Error('Sign in again to resend the verification email.');
        await sendEmailVerification(auth.currentUser, { url: window.location.origin + '/?v=login' });
    },
    async googleSignIn() {
        try {
            const provider = new GoogleAuthProvider();
            provider.setCustomParameters({ prompt: 'select_account' });
            const credential = await signInWithPopup(auth, provider);
            return await completeAppSession({ name: credential.user.displayName || '' });
        } catch (error) { throw getAuthError(error); }
    },
    async resetPassword(email) {
        try { await sendPasswordResetEmail(auth, String(email || '').trim(), { url: window.location.origin + '/?v=login' }); }
        catch (error) { throw getAuthError(error); }
    },
    async beginPhoneSignIn(mobile) {
        try { loginConfirmation = await signInWithPhoneNumber(auth, normalizeIndianMobile(mobile), getVerifier('firebase-recaptcha-container')); }
        catch (error) { throw getAuthError(error); }
    },
    async confirmPhoneSignIn(code) {
        if (!loginConfirmation) throw new Error('Request a verification code first.');
        try {
            const credential = await loginConfirmation.confirm(String(code || '').trim());
            loginConfirmation = null;
            return await completeAppSession({ name: credential.user.displayName || '' });
        } catch (error) { throw getAuthError(error); }
    },
    async beginPhoneLink(mobile) {
        if (!auth.currentUser) throw new Error('Create your email account first.');
        try { signupConfirmation = await linkWithPhoneNumber(auth.currentUser, normalizeIndianMobile(mobile), getVerifier('firebase-signup-recaptcha-container')); }
        catch (error) { throw getAuthError(error); }
    },
    async confirmPhoneLink(code) {
        if (!signupConfirmation) throw new Error('Request a verification code first.');
        try { await signupConfirmation.confirm(String(code || '').trim()); signupConfirmation = null; }
        catch (error) { throw getAuthError(error); }
    },
    async completeProfile(profile) {
        const user = auth.currentUser;
        if (!user) throw new Error('Your sign-in expired. Sign in again.');
        if (profile.name && profile.name.trim() !== user.displayName) await updateProfile(user, { displayName: profile.name.trim() });
        const result = await completeAppSession(profile);
        if (!result.profileRequired && !result.mfaRequired) pendingSignup = false;
        return result;
    },
    async resumeSession() {
        const user = auth.currentUser;
        if (!user || pendingSignup || appSessionBusy) return null;
        if (user.email && !user.emailVerified && user.providerData.some(provider => provider.providerId === 'password')) return null;
        return completeAppSession({ name: user.displayName || '' });
    },
    async signOut() {
        pendingSignup = false;
        loginConfirmation = null;
        signupConfirmation = null;
        try { loginVerifier?.clear(); } catch (_) {}
        try { signupVerifier?.clear(); } catch (_) {}
        loginVerifier = null;
        signupVerifier = null;
        await signOut(auth);
    }
};

window.cricFirebase = firebaseAuth;
window.firebaseAuthReady = new Promise(resolve => {
    const unsubscribe = onAuthStateChanged(auth, user => {
        authInitialUser = user;
        window.firebaseAuthUser = user;
        resolve(user);
        unsubscribe();
        if (user && !pendingSignup) {
            firebaseAuth.resumeSession().then(result => {
                if (result?.profileRequired) window.handleFirebaseProfileRequired?.(user);
                else if (result?.mfaRequired) window.showAdminMfa?.();
                else if (result?.user) window.cricAuthFinish?.(result.user, { backgroundRestore: true });
            }).catch(error => {
                if (error.message && !/email/i.test(error.message)) console.warn('Firebase session restore:', error.message);
            });
        }
    });
});
