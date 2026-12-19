// Makes the app folder efbX runs, and its zip: `npm run efbx:package` for submission, or
// `npm run efbx:package -- https://qa.where2fly.today` for DevEnv. Writes to efbx/dist.
import { cpSync, existsSync, mkdirSync, readFileSync, rmSync, writeFileSync } from 'node:fs';
import { dirname, join, relative } from 'node:path';
import { zipSync } from 'fflate';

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

const name = `where2fly-efbx-${version}${site === PRODUCTION ? '' : `-${new URL(site).hostname}`}`;
const folder = join(root, 'dist', name);
rmSync(folder, { recursive: true, force: true });

for (const file of FILES) {
    mkdirSync(dirname(join(folder, file)), { recursive: true });
    cpSync(join(root, file), join(folder, file));
}

// Whatever main.html says in the repo: a test address must never reach the submission
const main = readFileSync(join(folder, 'main.html'), 'utf8');
const tag = /(name="w2f-site" content=")[^"]*/;
if (!tag.test(main)) { throw new Error('main.html has no w2f-site tag'); }
writeFileSync(join(folder, 'main.html'), main.replace(tag, `$1${site}`));

writeFileSync(`${folder}.zip`, zipSync(Object.fromEntries(FILES.map((file) => [file, new Uint8Array(readFileSync(join(folder, file)))])), { level: 9 }));
console.log(`${relative(process.cwd(), folder)} and .zip, loading the app from ${site}`);
