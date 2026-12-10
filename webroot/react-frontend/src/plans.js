/**
 * Display copy for the CareerPass access passes. Used by the Pricing / Plans
 * pages; import from here rather than re-declaring prices per component.
 *
 * These are one-time passes for a fixed period — not recurring subscriptions.
 *
 * The server has its own copy in `src/Payment/Plans.php` and always computes the
 * checkout amount from there — keep `id` / `name` / `days` / `price` in sync
 * between the two files.
 */
export const PLANS = [
    {
        id: '7-day',
        name: '7-Day Access',
        tagline: "For when the exam is just days away and you need to cram.",
        badge: null,
        price: 49,
        days: 7,
        highlight: false,
        features: [
            { label: 'Full reviewer access', comingSoon: false },
            { label: 'Practice exams', comingSoon: false },
            { label: 'Progress tracking', comingSoon: true },
        ],
    },
    {
        id: '30-day',
        name: '30-Day Access',
        tagline: 'The steady month-long review most passers actually do.',
        badge: 'Most Popular',
        price: 174.07,
        days: 30,
        highlight: true,
        features: [
            { label: 'Full reviewer access', comingSoon: false },
            { label: 'Practice exams', comingSoon: false },
            { label: 'Mock exams', comingSoon: true },
            { label: 'Progress tracking', comingSoon: true },
            { label: 'Content updates', comingSoon: true },
        ],
    },
    {
        id: '90-day',
        name: '90-Day Access',
        tagline: 'Start early and review at your own pace — best value.',
        badge: 'Best Value',
        price: 399,
        days: 90,
        highlight: false,
        features: [
            { label: 'Everything in 30-Day Access', comingSoon: false },
            { label: 'A full quarter of access', comingSoon: false },
            { label: 'Lowest cost per day', comingSoon: false },
        ],
    },
];

/** Feature matrix for the "Compare what's included" table (one column per plan). */
export const COMPARISON = [
    { label: 'Full reviewer access', comingSoon: false, values: [true, true, true] },
    { label: 'Practice exams', comingSoon: false, values: [true, true, true] },
    { label: 'Progress tracking', comingSoon: true, values: [true, true, true] },
    { label: 'Mock exams', comingSoon: true, values: [false, true, true] },
    { label: 'Content updates', comingSoon: true, values: [false, true, true] },
    { label: 'Access period', comingSoon: false, values: ['7 days', '30 days', '90 days'] },
];
