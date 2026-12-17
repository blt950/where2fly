// A stand-in for efbX, for running the app in a browser: `npm run efbx:dev`, or with another site,
// `npm run efbx:dev -- https://qa.where2fly.today`. On its own port, so the app is cross-origin as in efbX.
import { createServer } from 'node:http';
import { readFile } from 'node:fs/promises';
import { resolve } from 'node:path';

const site = (process.argv[2] ?? 'http://localhost:8080').replace(/\/+$/, '');
const port = Number(process.env.PORT ?? 5600);
const root = resolve(import.meta.dirname, '..');
// Like efbX's, but gone when this stops
const store = new Map();

const json = (response, body, status = 200) => {
    response.writeHead(status, { 'Content-Type': 'application/json' });
    response.end(JSON.stringify(body));
};
const html = async (response, file) => {
    const text = await readFile(resolve(root, file), 'utf8');
    response.writeHead(200, { 'Content-Type': 'text/html', 'Cache-Control': 'no-store' });
    response.end(text.replace(/(name="w2f-site" content=")[^"]*/, `$1${site}`));
};

const privateStore = ({ appFolder, userId, action, key, value }) => {
    const id = JSON.stringify([appFolder, userId, key]);

    switch (action) {
        case 'get': return { ok: true, found: store.has(id), value: store.get(id) };
        case 'set': store.set(id, value); return { ok: true };
        case 'remove': return { ok: true, removed: store.delete(id) };
        default: return { ok: false, error: `Unknown action ${action}` };
    }
};

createServer(async (request, response) => {
    const { pathname } = new URL(request.url, 'http://efbx');

    if (pathname === '/') { return html(response, 'dev/shell.html'); }
    if (pathname === '/efbFiles/where2fly/main.html') { return html(response, 'main.html'); }
    if (pathname === '/efbFiles/where2fly/json/config.json') { return json(response, { appfolder: 'where2fly', appID: 'DEV', initSrc: 'main.html' }); }
    if (pathname === '/efbx/settings/get') { return json(response, { root: { loggedInUserID: 42 } }); }
    if (pathname === '/efbx/private-store' && request.method === 'POST') {
        const chunks = [];
        for await (const chunk of request) { chunks.push(chunk); }

        return json(response, privateStore(JSON.parse(Buffer.concat(chunks).toString())));
    }

    // efbX's server doesn't know our pages' addresses either
    return json(response, { error: 'Not found' }, 404);
}).listen(port, () => console.log(`Fake efbX on http://localhost:${port}, running the app from ${site}`));
