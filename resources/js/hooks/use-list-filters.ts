import { router } from '@inertiajs/react';
import { useState } from 'react';
import { useClearFiltersOnEscape } from '@/hooks/use-clear-filters-on-escape';

/**
 * Query-string filter state for a list page: visiting with merged filters,
 * clearing one or all of them, and the Esc shortcut behind Clear Filters.
 *
 * `empty` holds the reset value of every field that counts as a filter, so a
 * field left out of it (a sort, a tab that is not a filter) survives a clear.
 *
 * `only` names the props a filter change can alter (the list and `filters`),
 * so the visit is a partial reload and the server skips the rest of the page,
 * such as option lists and counts. Leave it out to reload every prop.
 */
export function useListFilters<T extends Record<string, string>>({
    url,
    filters,
    empty,
    searchField = 'q',
    only,
}: {
    url: string;
    filters: T;
    empty: Partial<T>;
    searchField?: keyof T & string;
    only?: string[];
}) {
    const [searchKey, setSearchKey] = useState(0);

    const visit = (next: Partial<T>) => {
        router.get(
            url,
            { ...filters, ...next },
            {
                preserveState: true,
                preserveScroll: true,
                replace: true,
                ...(only ? { only } : {}),
            },
        );
    };

    /** Clears specific fields, resetting the uncontrolled search input with it. */
    const clear = (next: Partial<T>) => {
        if (searchField in next) {
            setSearchKey((key) => key + 1);
        }

        visit(next);
    };

    const clearAll = () => {
        setSearchKey((key) => key + 1);
        visit(empty);
    };

    const hasActiveFilters = Object.keys(empty).some(
        (field) => filters[field] !== empty[field],
    );

    useClearFiltersOnEscape(hasActiveFilters, clearAll);

    return { visit, clear, clearAll, hasActiveFilters, searchKey };
}
