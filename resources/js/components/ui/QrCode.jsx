import { encode } from 'uqr';

// A link as a QR code. Dark on white whatever the theme: cameras need it that way round.
const QrCode = ({ url, label }) => {
    const { data, size } = encode(url, { border: 3 });
    const path = data.flatMap((row, y) => row.map((dark, x) => (dark ? `M${x} ${y}h1v1h-1z` : ''))).join('');

    return (
        <svg className="qr-code" viewBox={`0 0 ${size} ${size}`} role="img" aria-label={label} shapeRendering="crispEdges">
            <rect width={size} height={size} fill="#fff" />
            <path d={path} fill="#000" />
        </svg>
    );
};

export default QrCode;
