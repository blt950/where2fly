import { useEffect, useState, useRef } from 'react';
import CardStatus from './ui/CardStatus';
import CurrencyDropdown from './ui/CurrencyDropdown';

import { readStored, readStoredText, writeStored } from './utils/storage';
import { useScenery } from './utils/useScenery';

const CURRENCY_KEY = 'currency';
const CURRENCIES = [
    { code: 'EUR', symbol: '€' },
    { code: 'USD', symbol: '$' },
    { code: 'GBP', symbol: '£' },
    { code: 'AUD', symbol: 'A$' },
    { code: 'CAD', symbol: 'C$' },
];

// Earlier versions stored the bare code, not JSON; either way only a known currency counts
const readCurrency = () => {
    const stored = readStored(CURRENCY_KEY) ?? readStoredText(CURRENCY_KEY);

    return CURRENCIES.some(({ code }) => code === stored) ? stored : 'EUR';
};

// Added here and not stored, as the sync compares and overwrites the links we have
const withCampaign = (link) => {
    if (!/^https?:\/\/([\w-]+\.)*flightsim\.to\//i.test(link)) return link;

    const url = new URL(link);
    url.searchParams.set('utm_campaign', 'where2fly.today');

    return url.href;
};

const hasPrice = (item) => item.fsac && item.cheapestPrice.EUR > 0;

const AddScenery = ({ icao, className }) => (
    <a href={route('scenery.create', { icao })} className={`btn ${className}`}>
        <i className="fa-sharp fa-plus"></i> Add missing scenery
    </a>
);

const NoScenery = ({ icao }) => (
    <div className="scenery-empty">
        <i className="fa-sharp fa-map" aria-hidden="true"></i>
        <h3>No scenery for {icao} yet</h3>
        <p>Know of one? Add it and help other pilots.</p>
        <AddScenery icao={icao} className="btn-success" />
    </div>
);

function SceneryCard({ airportId, onClose, inTab = false }) {
    const tabsRef = useRef(null);
    const { data, failed, retry } = useScenery(airportId);
    const [selectedSimulator, setSelectedSimulator] = useState(null);
    const [currency, setCurrency] = useState(readCurrency);

    const formatPrice = (prices) =>
        `${CURRENCIES.find(({ code }) => code === currency).symbol}${parseFloat(prices[currency]).toFixed(2)}`;
    const isDiscounted = (item) =>
        item.onSale && parseFloat(item.oldPrice?.[currency]) > parseFloat(item.cheapestPrice[currency]);

    // Keep the chosen simulator selected between airports.
    useEffect(() => {
        if (!data || !selectedSimulator || !tabsRef.current) return;

        const index = Object.keys(data).indexOf(selectedSimulator);
        if (index >= 0) tabsRef.current.selectedIndex = index;
    }, [data, selectedSimulator]);

    useEffect(() => {
        writeStored(CURRENCY_KEY, currency);
    }, [currency]);

    return (
        <div className="popup-card">
        {data !== null ? (
            <>
                {/* In a tab, the tab already names the card and there's nothing to close */}
                {!inTab && (
                    <div className="d-flex justify-content-between">
                        <h2>Scenery</h2>
                        <button className="btn-close" aria-label="Close scenery card" onClick={onClose}></button>
                    </div>
                )}

                {Object.keys(data).length === 0 ? (
                    <NoScenery icao={airportId} />
                ) : (
                    <u-tabs ref={tabsRef} key={Object.keys(data).join('|')}>
                        <div className="d-flex flex-row justify-content-between">
                            <u-tablist>
                                {Object.keys(data).map((key, index) => (
                                    <u-tab key={key} aria-selected={index === 0 ? "true" : "false"} aria-controls={key} onClick={() => setSelectedSimulator(key)}>{key}</u-tab>
                                ))}
                            </u-tablist>

                            <CurrencyDropdown currencies={CURRENCIES} currency={currency} setCurrency={setCurrency}/>
                        </div>

                        {Object.keys(data).map((key) => (
                            <u-tabpanel id={key} key={key}>
                                {data[key].map((item, index) => (
                                    <a href={withCampaign(item.link)} target="_blank" key={index} className="scenery-row" data-scenery-id={item.id}>
                                        <div>
                                            <div className="title d-flex flex-row justify-content-between align-items-center">
                                                <div className="d-flex align-items-center flex-wrap">
                                                    <span className="developer">{item.developer}</span>
                                                </div>
                                            </div>

                                            {hasPrice(item) && (
                                               <p className="mb-1" style={{marginTop: '-5px'}}>
                                                    From&nbsp;
                                                    {isDiscounted(item) && <><s>{formatPrice(item.oldPrice)}</s>&nbsp;</>}
                                                    {formatPrice(item.cheapestPrice)}
                                                </p>
                                            )}

                                            {item.payware > 0 ? (
                                                <span className="badge bg-info">Payware
                                                    {(item.fsac && item.ratingAverage > 0) && (
                                                        <>
                                                        &nbsp;
                                                        <span className="star"><i className="fa-sharp fa-star"></i>{parseFloat(item.ratingAverage).toFixed(1)}</span>
                                                        </>
                                                    )}
                                                </span>
                                            ) : (
                                                (item.payware == -1 ? (
                                                    <span className="badge bg-danger">Included in simulator</span>
                                                ) : (
                                                    <span className="badge bg-success">Freeware</span>
                                                ))
                                            )}
                                        </div>
                                        <div className="d-flex align-items-center">
                                            {(item.fsac ? (
                                                <>
                                                See prices
                                                <i className="fa-sharp fa-solid fa-chevron-right fs-5"></i>
                                                </>
                                            ) : (
                                                (item.payware != -1 && (
                                                    <>
                                                    { item.linkDomain }
                                                    <i className="fa-sharp fa-solid fa-chevron-right fs-5"></i>
                                                    </>
                                                ))
                                            ))}
                                        </div>
                                    </a>
                                ))}
                            </u-tabpanel>
                        ))}
                    </u-tabs>
                )}

                {Object.keys(data).length > 0 && (
                    <div className="d-flex flex-row justify-content-between align-items-end flex-wrap">
                        {Object.values(data).flat().some(hasPrice) && <span className="pb-1">Prices are excl. tax.</span>}
                        <AddScenery icao={airportId} className="btn-outline-success btn-sm mt-3 ms-auto" />
                    </div>
                )}
            </>
        ) : (
            <CardStatus name="scenery" failed={failed} onRetry={retry} onClose={inTab ? undefined : onClose} />
        )}
        </div>
    )
}

export default SceneryCard;
