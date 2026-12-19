import { getHost } from '../host/host';
import { trackInteraction } from '../utils/metrics';

const SimbriefLink = ({ direction, primaryIcao, secondaryIcao }) => {
    const simbriefUrl = `orig=${direction == false ? primaryIcao : secondaryIcao}&dest=${direction == false ? secondaryIcao : primaryIcao}`;

    // efbX's own SimBrief app. Its SDK documents no way to pass the route along
    if (getHost().canOpenApp('simbrief')) {
        const open = () => {
            trackInteraction('Open SimBrief in efbX');
            getHost().openApp('simbrief');
        };

        return (
            <button type="button" className="btn btn-outline-light btn-sm" onClick={open}>
                <span>SimBrief</span> <i className="fa-sharp fa-up-right-from-square"></i>
            </button>
        );
    }

    return (
        <>
            {primaryIcao !== null ? (
                <a className="btn btn-outline-light btn-sm" href={`https://dispatch.simbrief.com/options/custom?${simbriefUrl}&utm_campaign=where2fly.today`} target="_blank">
                    <span>SimBrief</span> <i className="fa-sharp fa-up-right-from-square"></i>
                </a>
            ) : (
                <a className="btn btn-outline-light btn-sm" href={`https://dispatch.simbrief.com/options/custom?dest=${secondaryIcao}&utm_campaign=where2fly.today`} target="_blank">
                    <span>SimBrief</span> <i className="fa-sharp fa-up-right-from-square"></i>
                </a>
            )}
        </>
    );
};

export default SimbriefLink;