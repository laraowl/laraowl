import { Activity, ChartNoAxesColumn, Shield } from 'lucide-react';

export type Placeholder = {
    shape: 'bars' | 'area' | 'traffic' | 'ring' | 'waterfall';
    title: string;
    color: string;
    accent?: string;
    size?: 'normal' | 'compact' | 'mini';
    hint?: string;
};

const heights = [
    14, 23, 18, 32, 26, 43, 34, 21, 39, 53, 32, 23, 28, 17, 25, 42, 34, 19, 28,
    15, 21, 38, 50, 36, 25, 29, 43, 58, 32, 22, 29, 13,
];
const curve =
    'M0 75 Q12 68 20 71 T39 60 T56 63 T74 47 T94 57 T117 65 T147 57 T177 71 T203 58 T223 62 T242 46 T261 53 T284 42 T302 60 T320 51';

export function EmptyChart({
    shape,
    title,
    color,
    accent,
    size = 'normal',
    hint = 'Try a wider time range.',
}: Placeholder) {
    const Icon =
        shape === 'bars'
            ? ChartNoAxesColumn
            : shape === 'ring'
              ? Shield
              : Activity;
    const mini = size === 'mini';

    return (
        <div
            className="pointer-events-none relative flex size-full items-center justify-center overflow-hidden text-center"
            role="img"
            aria-label={
                mini || size === 'compact' ? title : title + '. ' + hint
            }
        >
            {shape === 'ring' ? (
                <svg
                    aria-hidden="true"
                    viewBox="0 0 100 100"
                    className="absolute size-full opacity-25"
                >
                    <circle
                        cx="50"
                        cy="50"
                        r="45"
                        stroke={color}
                        strokeWidth="5"
                        strokeDasharray="4 4"
                        fill="none"
                    />
                </svg>
            ) : (
                <svg
                    aria-hidden="true"
                    viewBox="0 0 320 100"
                    preserveAspectRatio="none"
                    className="absolute inset-0 size-full"
                >
                    {!mini &&
                        [20, 50, 80].map((y) => (
                            <path
                                key={y}
                                d={`M0 ${y}H320`}
                                stroke="currentColor"
                                strokeOpacity=".08"
                                strokeDasharray="3 5"
                                vectorEffect="non-scaling-stroke"
                            />
                        ))}
                    {shape === 'waterfall' ? (
                        [0, 1, 2, 3, 4].map((n) => (
                            <rect
                                key={n}
                                x={n * 58 + 5}
                                y={n * 18 + 9}
                                rx="3"
                                width={n % 2 === 0 ? 74 : 48}
                                height="9"
                                opacity=".12"
                                fill={color}
                            />
                        ))
                    ) : shape === 'bars' ? (
                        heights.map((height, i) => (
                            <g key={i} opacity=".13">
                                <rect
                                    x={i * 10 + 1}
                                    y={95 - height}
                                    width="7"
                                    height={height}
                                    rx="1.5"
                                    fill={color}
                                />
                                {accent && i % 3 === 1 && (
                                    <rect
                                        x={i * 10 + 1}
                                        y={87 - height}
                                        width="7"
                                        height="7"
                                        rx="1.5"
                                        fill={accent}
                                    />
                                )}
                            </g>
                        ))
                    ) : (
                        <>
                            <path
                                d={curve + ' V100 H0 Z'}
                                fill={color}
                                fillOpacity=".05"
                            />
                            <path
                                d={curve}
                                fill="none"
                                stroke={color}
                                strokeOpacity=".28"
                                strokeWidth="1.5"
                                strokeDasharray="4 4"
                                vectorEffect="non-scaling-stroke"
                            />
                            {shape === 'traffic' && (
                                <path
                                    d="M0 86 Q20 60 48 79 T97 68 T145 82 T215 74 T263 65 T320 76"
                                    fill="none"
                                    stroke={accent}
                                    strokeOpacity=".24"
                                    strokeDasharray="3 5"
                                    vectorEffect="non-scaling-stroke"
                                />
                            )}
                        </>
                    )}
                </svg>
            )}
            {mini ? (
                <span className="relative text-xs text-muted-foreground">
                    —
                </span>
            ) : (
                <div className="relative mx-2 flex flex-col items-center gap-1 rounded-xl bg-card/95 px-3 py-2">
                    {size === 'normal' && (
                        <Icon
                            aria-hidden="true"
                            className="mb-1 size-4 text-muted-foreground"
                        />
                    )}
                    <span className="text-xs font-medium text-foreground">
                        {title}
                    </span>
                    {size === 'normal' && (
                        <span className="text-xs text-muted-foreground">
                            {hint}
                        </span>
                    )}
                </div>
            )}
        </div>
    );
}
