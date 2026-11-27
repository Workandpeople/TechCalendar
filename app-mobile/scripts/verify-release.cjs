const fs = require('node:fs');
const path = require('node:path');

const root = path.resolve(__dirname, '..');
const config = fs.readFileSync(path.join(root, 'src/config.generated.ts'), 'utf8');
if (!/^export const API_BASE_URL = ['"]https:\/\/cofrac\.geniuscontrole\.com\/api['"];\s*$/.test(config)) {
  throw new Error('Release refused: the production CRM endpoint is required.');
}
const android = JSON.parse(fs.readFileSync(path.join(root, 'android/app/google-services.json'), 'utf8'));
if (android.project_info.project_id !== 'techcalendar-f181d'
  || !android.client.some(client => client.client_info.android_client_info?.package_name === 'fr.geniuscontrole.techcalendar.android')) {
  throw new Error('Release refused: Firebase Android configuration does not match this application.');
}
const ios = fs.readFileSync(path.join(root, 'ios/TechCalendarMobile/GoogleService-Info.plist'), 'utf8');
if (!ios.includes('<string>techcalendar-f181d</string>') || !ios.includes('<string>fr.geniuscontrole.techcalendar.ios</string>')) {
  throw new Error('Release refused: Firebase iOS configuration does not match this application.');
}
console.log('Production CRM and Firebase application identifiers verified.');
