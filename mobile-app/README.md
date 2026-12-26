# CricketDep Mobile App (Capacitor: Android + iOS)

Ek hi CricketDep web codebase ko Android (`.aab` / `.apk`) aur iPhone (`.ipa`) app mein convert karne ke liye Capacitor wrapper.

## 1. Live Server URL Set Karo
`capacitor.config.json` mein `server.url` ko apne live HTTPS domain par set karo (abhi testing ke liye ngrok URL dala hai).
Har change ke baad sync run karo:
```bash
cd mobile-app
npx cap sync
```

## 2. Android Build (`.aab` for Play Store)
1. PC par **Java JDK 17+** aur **Android Studio** install karo.
2. Open karo:
   ```bash
   npx cap open android
   ```
3. `android/app/src/main/AndroidManifest.xml` mein permissions add karo:
   - `CAMERA`
   - `RECORD_AUDIO`
   - `INTERNET`
4. Native Camera + Score Overlay streaming ke liye **RootEncoder** (`com.github.pedroSG94.RootEncoder:library`) add karke `RtmpStreamer` Capacitor plugin register karo (jo `overlay.html?match_id=ID` ko WebView filter se video stream par composite karta hai).
5. Android Studio mein **Build -> Generate Signed Bundle / APK -> Android App Bundle (.aab)** se Play Store build banao.

## 3. iPhone / iOS Build (`.ipa` for App Store)
1. `ios/` project already generated hai. Build ke liye **Mac + Xcode** ya **Codemagic** (cloud macOS CI/CD) use karo:
   ```bash
   npx cap open ios
   ```
2. `ios/App/App/Info.plist` mein `NSCameraUsageDescription` aur `NSMicrophoneUsageDescription` add karo.
3. Native Camera + Score Overlay streaming ke liye **HaishinKit** (Swift Package Manager) add karke `RtmpStreamer` Capacitor plugin implement karo.
4. Xcode mein **Product -> Archive -> Distribute App** se App Store Connect par `.ipa` upload karo.
