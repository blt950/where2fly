import { Fragment, useEffect, useLayoutEffect, useRef, useState } from 'react';

import { postForm, reportError } from '../utils/http';
import { trackInteraction } from '../utils/metrics';
import FieldError from './FieldError';

const FOLDERS = [
    ['Microsoft Store or Game Pass', 'fa-xbox', '%LOCALAPPDATA%\\Packages\\Microsoft.Limitless_8wekyb3d8bbwe\\LocalCache'],
    ['Steam', 'fa-steam', '%APPDATA%\\Microsoft Flight Simulator 2024'],
];

const codesOf = (text) => text.split(/\r\n|\r|\n/).map((line) => line.trim().toUpperCase()).filter(Boolean);

const plural = (count, word) => `${count} ${word}${count === 1 ? '' : 's'}`;

const headline = ({ added, count }) => {
    if (added > 0) { return `${plural(added, 'airport')} added to your list`; }
    if (count > 0) { return 'Your list already has every airport in this file'; }

    return 'No add-on airports found in this file';
};

// A folder in Windows, broken only after its backslashes, and a button that copies it
const Folder = ({ name, icon, path }) => {
    const code = useRef(null);
    const [copied, setCopied] = useState(false);

    useEffect(() => {
        if (!copied) { return undefined; }
        const timer = setTimeout(() => setCopied(false), 2000);

        return () => clearTimeout(timer);
    }, [copied]);

    const copy = async () => {
        try {
            await navigator.clipboard.writeText(path);
            setCopied(true);
        } catch {
            // Refused or missing (plain http): selected, so Ctrl+C is all that's left to do
            window.getSelection().selectAllChildren(code.current);
        }
    };

    return (
        <div className="list-import-folder">
            <span><i className={`fab fa-fw ${icon}`} aria-hidden="true"></i> {name}</span>
            <button type="button" className="btn btn-outline-light btn-sm" onClick={copy}>
                <i className={`fa-sharp ${copied ? 'fa-check' : 'fa-copy'}`} aria-hidden="true"></i>{' '}
                {copied ? 'Copied' : 'Copy'} <span className="visually-hidden">the {name} folder</span>
            </button>
            <code ref={code}>{path.split('\\').map((part, i) => <Fragment key={part}>{i > 0 && <>\<wbr /></>}{part}</Fragment>)}</code>
            <span className="visually-hidden" aria-live="polite">{copied && 'Folder copied'}</span>
        </div>
    );
};

// One more thing to add: what it is, and under it where it came from
const Choice = ({ id, title, detail, ...input }) => (
    <div className="form-check">
        <input className="form-check-input" type="checkbox" id={id} {...input} />
        <label className="form-check-label" htmlFor={id}>{title} <span className="list-import-hint">{detail}</span></label>
    </div>
);

// Packages that gave no airport, under the reason why
const Skipped = ({ title, detail, items }) => (items.length > 0 && (
    <div className="list-import-skipped">
        <b>{title}</b>
        <p className="list-import-hint">{detail}</p>
        <ul>
            {items.map((item) => <li key={item.package}>{item.icao && <b>{item.icao} </b>}{item.package}</li>)}
        </ul>
    </div>
));

// The import tool under the list's Airports field: an MSFS 2024 Content.xml is read on the server
// and its airports go into the field. `airports` is the field's text, `onChange` replaces it.
const MsfsImport = ({ airports, onChange }) => {
    const fileInput = useRef(null);
    const expander = useRef(null);
    const toggle = useRef(null);
    const summary = useRef(null);
    // The file behind the result on screen, kept to read it again when the Asobo and Microsoft box changes
    const file = useRef(null);
    // What the import put in the field, so reading again (or Undo) takes exactly that back out
    const imported = useRef([]);
    const [loading, setLoading] = useState(false);
    const [error, setError] = useState(null);
    const [result, setResult] = useState(null);

    // The result replaces the steps, and with them the button that had focus. A layout effect, as a
    // later one could take the focus back from what the user did next (Undo).
    const hasResult = result !== null;
    useLayoutEffect(() => {
        if (hasResult) { summary.current.focus(); }
    }, [hasResult]);

    const listed = new Set(codesOf(airports));
    const withoutImported = () => codesOf(airports).filter((code) => !imported.current.includes(code));

    const read = async (source, includeNative) => {
        setLoading(true);
        setError(null);

        try {
            // A copy in memory: browsers refuse to upload a file that changed on disk since it was picked
            const copy = new File([await source.arrayBuffer()], source.name, { type: source.type });
            const body = new FormData();
            body.append('content_xml', copy);
            body.append('include_native', includeNative ? '1' : '0');

            const response = await postForm(route('list.import.msfs'), body);
            const json = await response.json().catch(() => null);

            if (!response.ok || !json) {
                // Only a refused file (422) comes with a message written for the user. A 413 is PHP's own limit.
                setError({
                    413: 'That file is too large to be a Content.xml. Check that you chose the right one.',
                    422: json?.message,
                    429: 'That was a lot of imports. Wait a minute, then try again.',
                }[response.status] ?? 'Something went wrong while reading the file. Please try again.');

                return;
            }

            file.current = copy;
            const kept = withoutImported();
            imported.current = (json.suggestion ? json.suggestion.split('\n') : []).filter((code) => !kept.includes(code));
            onChange([...kept, ...imported.current].join('\n'));
            setResult({ ...json, added: imported.current.length });
        } catch (e) {
            reportError(e);
            setError('The file could not be uploaded. Check your connection and try again.');
        } finally {
            setLoading(false);
        }
    };

    // While reading, controls ignore clicks instead of being disabled, which would drop keyboard focus
    const chooseFile = () => { if (!loading) { fileInput.current.click(); } };

    const pick = (event) => {
        const [picked] = event.target.files;
        // Cleared so picking the same file again (after restarting the sim) still fires a change
        event.target.value = '';

        if (picked) {
            trackInteraction('Uploading scenery');
            read(picked, result?.include_native ?? false);
        }
    };

    const undo = () => {
        onChange(withoutImported().join('\n'));
        imported.current = [];
        file.current = null;
        setResult(null);
        setError(null);
        expander.current.open = false;
        toggle.current.focus();
    };

    const toggleGuess = (icao, checked) => {
        const codes = codesOf(airports);
        onChange((checked ? [...codes, icao] : codes.filter((code) => code !== icao)).join('\n'));
    };

    const found = new Set(result?.airports.map((airport) => airport.icao));
    const nativeCount = result?.include_native
        ? result.airports.filter((airport) => airport.category === 'native').length
        : result?.stats.native_only_available ?? 0;

    // One row per guessed airport: several packages can point at the same one
    const guesses = Object.entries((result?.needs_review ?? [])
        .filter((item) => item.suggested_icao && !found.has(item.suggested_icao))
        .reduce((byIcao, item) => ({ ...byIcao, [item.suggested_icao]: [...(byIcao[item.suggested_icao] ?? []), item.package] }), {}));
    // An Asobo or Microsoft package only matters while those airports are being added
    const unknown = result?.errors.filter((item) => result.include_native || item.category !== 'native') ?? [];
    const others = result?.needs_review.filter((item) => !item.suggested_icao) ?? [];
    const alreadyListed = result ? result.count - result.added : 0;

    return (
        <details className="list-import" ref={expander}>
            <summary ref={toggle}>
                <i className="fa-sharp fa-file-import" aria-hidden="true"></i> Import from MSFS 2024
                <span className="badge bg-primary text-black">New!</span>
                <i className="fa-sharp fa-chevron-down" aria-hidden="true"></i>
            </summary>
            <input type="file" hidden aria-label="Content.xml" accept=".xml,text/xml,application/xml" ref={fileInput} onChange={pick} />
            <span className="visually-hidden" aria-live="polite">{loading && 'Reading file'}</span>

            <div className="list-import-panel">
                {!hasResult && (
                    <>
                        <p>Fill your list with the airports you have add-on scenery for. MSFS keeps track of them in a file called <b>Content.xml</b>, on the PC you fly on.</p>
                        <ol>
                            <li>
                                <b>Copy the folder for your version</b>
                                {FOLDERS.map(([name, icon, path]) => <Folder key={name} name={name} icon={icon} path={path} />)}
                            </li>
                            <li>
                                <b>Choose Content.xml from that folder</b>
                                <p className="list-import-hint" id="msfs-import-where">Paste the folder into the “File name” box and press Enter. Content.xml is in the subfolder with your gamertag or user name. If you find more than one, choose the newest.</p>
                                <button type="button" className="btn btn-outline-primary btn-sm" aria-disabled={loading} aria-describedby="msfs-import-where" onClick={chooseFile}>
                                    {loading ? <><i className="fa-sharp fa-spinner-third fa-spin" aria-hidden="true"></i> Reading file</> : 'Choose file'}
                                </button>
                            </li>
                        </ol>
                    </>
                )}

                {hasResult && (
                    <>
                        <div className="list-import-summary" ref={summary} tabIndex="-1">
                            <div role="status">
                                <b>{result.added > 0 && <i className="fa-sharp fa-check" aria-hidden="true"></i>} {headline(result)}</b>
                                {result.added > 0 && alreadyListed > 0 && <div className="list-import-hint">{alreadyListed} more {alreadyListed === 1 ? 'was' : 'were'} already there</div>}
                            </div>
                            <button type="button" className="btn btn-link btn-sm" disabled={loading} onClick={undo}>{result.added > 0 ? 'Undo' : 'Close'}</button>
                        </div>

                        {(nativeCount > 0 || guesses.length > 0) && (
                            <div className="list-import-section">
                                <fieldset>
                                    <legend>Add more airports</legend>
                                    {nativeCount > 0 && (
                                        <Choice id="include_native" title="Asobo and Microsoft airports" detail={`${plural(nativeCount, 'airport')} in your file`}
                                            aria-disabled={loading} checked={result.include_native} onChange={(e) => { if (!loading) { read(file.current, e.target.checked); } }} />
                                    )}
                                    {guesses.map(([icao, packages]) => (
                                        <Choice key={icao} id={`guess-${icao}`} title={icao} detail={`Guessed from ${packages.join(', ')}`}
                                            checked={listed.has(icao)} onChange={(e) => toggleGuess(icao, e.target.checked)} />
                                    ))}
                                </fieldset>
                            </div>
                        )}

                        {unknown.length + others.length > 0 && (
                            <details className="list-import-section">
                                <summary>{plural(unknown.length + others.length, 'add-on')} not added</summary>
                                <Skipped items={unknown} title="Unknown airports" detail="We don’t have these in our database." />
                                <Skipped items={others} title="No airport code found"
                                    detail="Mostly aircraft, liveries and tools. If one is an airport, type its code in the list." />
                            </details>
                        )}
                    </>
                )}

                <div role="alert"><FieldError message={error} /></div>

                {hasResult ? (
                    <p className="list-import-hint">
                        Something missing? Start MSFS once to update the file, then{' '}
                        <button type="button" className="btn btn-link btn-sm" aria-disabled={loading} onClick={chooseFile}>upload it again</button>.
                    </p>
                ) : <p className="list-import-hint">We only read the file and never store it.</p>}
            </div>
        </details>
    );
};

export default MsfsImport;
