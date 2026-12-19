// Dates in each person's own locale and time zone.
export function formatTime(iso) {
    if (!iso) return '';
    return new Date(iso).toLocaleString(undefined, { dateStyle: 'medium', timeStyle: 'short' });
}

export function statusBadge(status) {
    return {
        sent: { text: __('Sent'), color: 'sky' },
        partly: { text: __('Partly imported'), color: 'amber' },
        imported: { text: __('Imported'), color: 'green' },
        outdated: { text: __('Outdated'), color: 'red' },
    }[status] ?? { text: status, color: 'default' };
}

// Classes for the marks of a run of text in the preview. The text itself is
// always rendered as text, never as HTML.
export function markClasses(marks = []) {
    return {
        'font-semibold': marks.includes('bold'),
        italic: marks.includes('italic'),
        underline: marks.includes('underline') || marks.includes('link'),
        'line-through': marks.includes('strike'),
        'text-blue-700 dark:text-blue-400': marks.includes('link'),
        'font-mono text-[0.85em]': marks.includes('code'),
        'align-super text-[0.75em]': marks.includes('superscript'),
        'align-sub text-[0.75em]': marks.includes('subscript'),
        'text-gray-500': marks.includes('code-placeholder'),
    };
}
