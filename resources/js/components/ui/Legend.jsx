// The score icons spelled out on the drawer layout (below xl), where touch has no hover to explain them
const Legend = ({ scoreTypes }) => (
    <div className="d-block d-xl-none">
        <ul className="ps-0 mt-3" style={{ fontSize: '0.7em', listStyleType: 'none' }}>
            {Object.entries(scoreTypes).map(([reason, type]) => (
                <li key={reason}>
                    <i className={`fa-sharp ${type.icon}`}></i> {type.desc}&nbsp;
                </li>
            ))}
        </ul>
    </div>
);

export default Legend;
