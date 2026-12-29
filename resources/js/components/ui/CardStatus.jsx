// What a card shows instead of its content: loading, or that it failed. `onClose` is left out in a tab.
const CardStatus = ({ name, failed, onRetry, onClose }) => (failed ? (
    <>
        <div className="d-flex justify-content-between" role="alert">
            <p>Couldn&apos;t load the {name}.</p>
            {onClose && <button className="btn-close" aria-label={`Close ${name} card`} onClick={onClose}></button>}
        </div>
        <button type="button" className="btn btn-outline-primary btn-sm" onClick={onRetry}>Try again</button>
    </>
) : (
    <p className="mb-0"><i className="fa-sharp fa-spinner-third fa-spin"></i>&nbsp;&nbsp;Loading</p>
));

export default CardStatus;
