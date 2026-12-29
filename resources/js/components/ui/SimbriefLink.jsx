import { getHost } from '../host/host';

const SimbriefLink = ({ direction, primaryIcao, secondaryIcao }) => {
    // efbX's own SimBrief app, which can't be given the route yet
    if (getHost().name === 'efbx') {
        return <button type="button" className="btn btn-outline-light btn-sm" onClick={() => window.top.openApp('simbrief', false)}>SimBrief</button>;
    }

    const simbriefUrl = `orig=${direction == false ? primaryIcao : secondaryIcao}&dest=${direction == false ? secondaryIcao : primaryIcao}`;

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