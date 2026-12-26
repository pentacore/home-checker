/**
 * What the chart components share: the shape of a series, the theme colours, and how labels, rows and ticks are made
 * from a list of series. The charts themselves only draw.
 */
export type ChartPoint = {
    /** The label of the point on the x axis; a series may skip a label the others have. */
    x: string;
    y: number;
    /** Drawn lighter, for a figure that is not final (a projection); a bar chart only. */
    faded?: boolean;
};

export type ChartSeries = {
    name: string;
    /** `chart-1` to `chart-6`, or a CSS colour; the next token of the theme when left out. */
    color?: string;
    /** Drawn in a light grey, for what is only there to compare with. */
    muted?: boolean;
    points: ChartPoint[];
};

/** The Tailwind chart tokens, in the order a series without a colour takes them. */
export const TOKENS = [
    'chart-1',
    'chart-2',
    'chart-3',
    'chart-4',
    'chart-5',
    'chart-6',
];

/** The CSS colour of a series: a token becomes its CSS variable, so light and dark follow the theme. */
export const colorOf = (color: string | undefined, index: number): string => {
    const chosen = color ?? TOKENS[index % TOKENS.length] ?? 'chart-1';

    return TOKENS.includes(chosen) ? `var(--${chosen})` : chosen;
};

/** What a series is drawn with. */
export const seriesColor = (series: ChartSeries, index: number): string =>
    series.muted === true
        ? 'color-mix(in srgb, var(--muted-foreground) 35%, transparent)'
        : colorOf(series.color, index);

/** A colour drawn lighter, for a faded point. */
export const fadedColor = (color: string): string =>
    `color-mix(in srgb, ${color} 38%, transparent)`;

/** The x labels of every series, in the order they first appear. */
export const labelsOf = (series: ChartSeries[]): string[] => {
    const seen = new Set<string>();

    for (const entry of series) {
        for (const point of entry.points) {
            seen.add(point.x);
        }
    }

    return [...seen];
};

/** A few evenly spread label positions, so that they never run into each other on a phone. */
export const tickIndexes = (
    labels: string[],
    formatX: (label: string) => string,
): number[] => {
    const count = labels.length;
    const widest = Math.max(0, ...labels.map((label) => formatX(label).length));
    const most = widest > 6 ? 4 : 6;

    if (count <= most) {
        return labels.map((_label, index) => index);
    }

    const step = (count - 1) / (most - 1);

    return [
        ...new Set(
            Array.from({ length: most }, (_v, i) => Math.round(i * step)),
        ),
    ];
};

export const escapeHtml = (text: string): string =>
    text
        .replaceAll('&', '&amp;')
        .replaceAll('<', '&lt;')
        .replaceAll('>', '&gt;')
        .replaceAll('"', '&quot;');

/**
 * At most `max` series to draw: when there are more, the `max - 1` with the largest sums stay and the rest are added into
 * one series named `otherName` (a point's `y` summed per label; faded when any point added into it is), which comes last.
 * `folded` lists the names that went into it, in the order they were given. The input is never changed, so a table can
 * still show every series exactly.
 */
export const foldSeries = (
    series: ChartSeries[],
    max: number,
    otherName: string,
): { drawn: ChartSeries[]; folded: string[] } => {
    if (series.length <= max) {
        return { drawn: series, folded: [] };
    }

    const sum = (entry: ChartSeries): number =>
        entry.points.reduce((total, point) => total + Math.abs(point.y), 0);
    const largest = new Set(
        series
            .map((entry, index) => ({ index, sum: sum(entry) }))
            .sort((a, b) => b.sum - a.sum || a.index - b.index)
            .slice(0, Math.max(1, max - 1))
            .map((entry) => entry.index),
    );
    const kept = series.filter((_entry, index) => largest.has(index));
    const rest = series.filter((_entry, index) => !largest.has(index));
    const together = new Map<string, ChartPoint>();

    for (const point of rest.flatMap((entry) => entry.points)) {
        const known = together.get(point.x);

        together.set(point.x, {
            x: point.x,
            y: (known?.y ?? 0) + point.y,
            faded: (known?.faded ?? false) || point.faded === true,
        });
    }

    return {
        drawn: [
            ...kept,
            {
                name: otherName,
                color: 'var(--muted-foreground)',
                points: [...together.values()],
            },
        ],
        folded: rest.map((entry) => entry.name),
    };
};
