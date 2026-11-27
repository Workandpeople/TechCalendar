# Tech Calendar Mobile

Application React Native reservee aux techniciens : planning Cofrac et MAR, documents authentifies, signalements sur place et notifications Firebase/APNs.

## Lancement

```bash
cd app-mobile
./start.sh ios
```

Android:

```bash
cd app-mobile
./start.sh android
```

Le serveur de production est `https://cofrac.geniuscontrole.com/api`. Pour cibler un autre backend en developpement :

```bash
TECHCALENDAR_API_URL=https://crm-dev.example.test/api ./start.sh ios
```

Options iOS utiles:

```bash
IOS_UDID="00008130-..." ./start.sh ios
IOS_DEVICE="Nom de l'iPhone" ./start.sh ios
IOS_SIMULATOR="iPhone 16" ./start.sh ios
```

Sans variable iOS, le script ouvre la sélection des devices disponibles via React Native.

## Architecture

- `src/api`: client HTTP JSON vers `/api/mobile/*`
- `src/storage`: stockage sécurisé du bearer token via Keychain
- `src/types`: contrats JSON partagés par les écrans
- `src/components/OnSiteReport.tsx`: preuve de passage et signalement via les services metier existants
- `src/notifications/push.ts`: autorisations Android/iOS, enregistrement et renouvellement du token
- `scripts/verify-release.cjs`: bloque un build distribue s’il pointe sur un ancien serveur ou un autre projet Firebase

## Backend requis

Endpoints Laravel:

- `POST /api/mobile/login`
- `GET /api/mobile/me`
- `GET /api/mobile/planning`
- `POST /api/mobile/logout`

Seuls les utilisateurs `role = 2` et `admin = false` peuvent ouvrir une session mobile.

Les donnees locales sont separees par serveur ; l’ancienne session est supprimee au premier lancement de cette mise a jour. La consultation hors ligne expire apres 24 heures. Un refus d’authentification ne doit pas restaurer un cache.

## Distribution

- iOS : bundle `fr.geniuscontrole.techcalendar.ios`, equipe `THUX247VUY`, TestFlight uniquement.
- Android : package `fr.geniuscontrole.techcalendar.android`, canal production public, connexion CRM obligatoire.
- Firebase : projet `techcalendar-f181d`. Les fichiers natifs non versionnes `GoogleService-Info.plist` et `google-services.json` sont requis.
- La cle de service Firebase Admin reste uniquement sur le serveur, hors depot et hors application mobile.
- La signature Android release exige les variables `TECHCALENDAR_KEYSTORE_PATH`, `TECHCALENDAR_KEYSTORE_PASSWORD`, `TECHCALENDAR_KEY_ALIAS` et `TECHCALENDAR_KEY_PASSWORD`. Aucune signature debug de secours.
- Les secrets et la cle de signature ne doivent jamais etre ajoutes a Git ni a une fiche de store.

Le backend fournit une politique de confidentialite publique a `/mobile/privacy`. Le compte de verification des stores est explicitement limite aux exemples fictifs par `crm.mobile_review_user_id` ; les routes natives et MAR reelles restent interdites a ce compte, meme en cas d’affectation accidentelle.

## Verification

```bash
npm ci
npm test -- --runInBand
npx tsc --noEmit
npm run lint
node scripts/verify-release.cjs
```

Les notifications natives sont traitees par la queue apres validation des changements. Pour MAR, la synchronisation compare les deux derniers instantanes valides : pas d’avalanche au premier chargement et pas de fausse annulation lors du deplacement de la fenetre de cache. Aucun changement n’est ecrit dans MYMAR par ces notifications.
