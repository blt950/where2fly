import { getHost } from '../host/host';

// A link to another flight tool. In efbX it opens efbX's own app for it instead, when there is
// one: `app` is its folder and `params` the query string it gets.
const ToolLink = ({ href, app, params, className = 'btn btn-outline-light btn-sm', icon = true, rel, children }) => {
    const { openApp } = getHost();

    if (openApp && app) {
        return <button type="button" className={className} onClick={() => openApp(app, params)}>{children}</button>;
    }

    return (
        <a className={className} href={href} target="_blank" rel={rel}>
            {children}{icon && <> <i className="fa-sharp fa-up-right-from-square"></i></>}
        </a>
    );
};

export default ToolLink;
