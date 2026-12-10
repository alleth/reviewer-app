import React from 'react';

/**
 * Small status pill for plan features that are included once launched rather
 * than live today. Matches the Tailwind light/dark palette used across the app.
 */
export default function ComingSoonBadge({ className = '' }) {
    return (
        <span
            className={`inline-flex shrink-0 items-center whitespace-nowrap rounded-full bg-amber-100 px-2 py-0.5 text-[11px] font-semibold leading-4 text-amber-800 ring-1 ring-inset ring-amber-200 dark:bg-amber-900/40 dark:text-amber-300 dark:ring-amber-800/60 ${className}`}
        >
            Coming Soon
        </span>
    );
}
