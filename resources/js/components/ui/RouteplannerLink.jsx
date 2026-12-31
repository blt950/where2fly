import ToolLink from './ToolLink';

const RouteplannerLink = ({ direction, primaryIcao, secondaryIcao }) => {
    const [orig, dest] = direction == false ? [primaryIcao, secondaryIcao] : [secondaryIcao, primaryIcao];
    const params = primaryIcao !== null ? `orig=${orig}&dest=${dest}` : `dest=${secondaryIcao}`;

    return (
        <ToolLink app="simbrief" params={params} href={`https://dispatch.simbrief.com/options/custom?${params}&utm_campaign=where2fly.today`}>
            <span>SimBrief</span>
        </ToolLink>
    );
};

export default RouteplannerLink;
