import { getHost } from '../host/host';

const NavigraphLink = ({ icao }) => {
    const url = `https://charts.navigraph.com/airport/${icao}?chartCategory=APP&informationSection=General&section=Charts&utm_campaign=where2fly.today`;

    const explainFirst = (event) => {
        const { ask, openLink } = getHost();

        if (!ask) { return; }

        event.preventDefault();
        ask({
            title: 'Navigraph',
            text: 'Navigraph isn’t supported in efbX. The link will open in your browser instead.',
            action: 'Open link',
        }, () => openLink(url));
    };

    return (
        <a className="btn btn-outline-light btn-sm" href={url} target="_blank" onClick={explainFirst}>
            Navigraph <i className="fa-sharp fa-up-right-from-square"></i>
        </a>
    );
};

export default NavigraphLink;
