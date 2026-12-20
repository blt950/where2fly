const PLANE = 'M0 -11 L9.5 10 L0 5 L-9.5 10 Z';

// Two wide loops of indecision, then a shallow climb to nowhere in particular
const Lost = () => (
    <svg className="error-icon" viewBox="0 0 140 64" aria-hidden="true">
        <path className="error-icon-trail" d="M4 54 C 12 52, 18 48, 24 43.5 C 32.5 31.5, 27 20, 18.5 26 C 9.5 31.5, 18.5 46, 32.5 46 C 40 46, 48 44, 56 40.5 C 64.5 28.5, 59 17, 50.5 23 C 41.5 28.5, 50.5 43, 64.5 43 C 76 43, 84 34, 94 26" />
        <path className="error-icon-plane" transform="translate(104 22) rotate(72)" d={PLANE} />
        <path className="error-icon-mark" d="M116 12.5 C 116 9.5, 120.5 9.4, 120.7 12.1 C 120.9 14.8, 118.2 14.7, 118.2 16.7" />
        <circle className="error-icon-debris" cx="118.2" cy="19.8" r="1.1" />
    </svg>
);

// A confident takeoff, one loop too many, then gravity wins
const Nosedive = () => (
    <svg className="error-icon" viewBox="0 0 140 92" aria-hidden="true">
        <path className="error-icon-trail" d="M14 20 C 38 8, 62 16, 67 31 C 71 44, 53 48, 50 37 C 47 26, 63 25, 73 38 C 82 50, 84 58, 88 65" />
        <path className="error-icon-ground" d="M16 78 H124 M77 68 L71 62 M101 68 L107 62" />
        <circle className="error-icon-debris" cx="72" cy="74" r="3" />
        <circle className="error-icon-debris" cx="63" cy="76.5" r="2" />
        <circle className="error-icon-debris" cx="106" cy="74.5" r="2.5" />
        <circle className="error-icon-debris" cx="114" cy="76.5" r="1.8" />
        <path className="error-icon-plane" transform="translate(89 65) rotate(150)" d={PLANE} />
    </svg>
);

// The drawings of views/errors/icons, which the Blade fallback pages keep inline: a crash for a 500,
// a lost plane for the rest
const ErrorIcon = ({ status }) => (status === 500 ? <Nosedive /> : <Lost />);

export default ErrorIcon;
