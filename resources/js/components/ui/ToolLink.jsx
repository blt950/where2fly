import { getHost } from '../host/host';
import { trackExternalLink } from '../../tracking/externalLinks';

// efbX's apps by folder, as the statistics name them
const APP_NAMES = { simbrief: 'Simbrief', windyPRO: 'Windy+', routemanual: 'RouteManual' };

// A link to another flight tool. In efbX it opens efbX's own app for it instead, when there is
// one: `app` is its folder and `params` the query string it gets.
const ToolLink = ({ href, app, params, className = 'btn btn-outline-light btn-sm', icon = true, rel, children }) => {
    const { openApp } = getHost();
    const content = <>{children}{icon && <> <i className="fa-sharp fa-up-right-from-square"></i></>}</>;

    if (openApp && app) {
        const open = () => {
            trackExternalLink({ button: `efbX: ${APP_NAMES[app] ?? app} opened` });
            openApp(app, params);
        };

        return <button type="button" className={className} onClick={open}>{content}</button>;
    }

    return <a className={className} href={href} target="_blank" rel={rel}>{content}</a>;
};

export default ToolLink;
