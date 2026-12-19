// Makes the zip efbX runs: `npm run efbx:package` for submission, always loading the live site, or
// `npm run efbx:package -- https://qa.where2fly.today` for DevEnv. Writes to efbx/dist.
import { existsSync, mkdirSync, readFileSync, writeFileSync } from 'node:fs';
import { join, relative } from 'node:path';
import { strToU8, zipSync } from 'fflate';

const PRODUCTION = 'https://where2fly.today';
const FILES = ['index.html', 'main.html', 'json/config.json', 'img/logo.png'];

const root = import.meta.dirname;
const site = (process.argv[2] ?? PRODUCTION).replace(/\/+$/, '');
const version = readFileSync(join(root, '../config/app.php'), 'utf8').match(/'version' *=> *'v?([^']+)'/)[1];

if (new URL(site).origin !== site) { throw new Error(`Not a site's address: ${site}`); }

// Kept out of git: the folder's name is made along with the developer's efbX API key
if (!existsSync(join(root, 'json/config.json'))) {
    console.error('Copy efbx/json/config.example.json to config.json, and set appfolder to the DevEnv folder (efbX: Settings → Developers).');
    process.exit(1);
}

const entries = Object.fromEntries(FILES.map((file) => [file, new Uint8Array(readFileSync(join(root, file)))]));

// Whatever main.html says in the repo: a test address must never reach the submission
const main = readFileSync(join(root, 'main.html'), 'utf8');
const tag = /(name="w2f-site" content=")[^"]*/;
if (!tag.test(main)) { throw new Error('main.html has no w2f-site tag'); }
entries['main.html'] = strToU8(main.replace(tag, `$1${site}`));

const suffix = site === PRODUCTION ? '' : `-${new URL(site).host.replace(':', '-')}`;
const zip = join(root, 'dist', `where2fly-efbx-${version}${suffix}.zip`);
mkdirSync(join(root, 'dist'), { recursive: true });
writeFileSync(zip, zipSync(entries, { level: 9 }));
console.log(`${relative(process.cwd(), zip)}, loading the app from ${site}`);
