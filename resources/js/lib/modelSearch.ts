/** A list with this many models or more gets a search field. */
export const SEARCH_FROM = 8;

export type ModelGroup<T> = {
    label: string | null;
    options: T[];
};

/** What a typed search is made of: its words, lowercase. */
export function searchWords(query: string): string[] {
    return query.toLowerCase().split(/\s+/).filter(Boolean);
}

const compact = (text: string) => text.replace(/[\s\-_./:]+/g, '');

/**
 * Whether a model answers a search: every word has to be somewhere in the
 * texts (its name, its id, its provider), in any order and any case. A word
 * also finds a name written with other dashes or dots, so "gpt5" finds
 * "gpt-5".
 */
export function matchesModel(words: string[], ...texts: string[]): boolean {
    if (words.length === 0) return true;
    const plain = texts.join(' ').toLowerCase();
    const bare = compact(plain);

    return words.every(
        (word) => plain.includes(word) || bare.includes(compact(word)),
    );
}

/**
 * The groups with only the models a search finds: a group that finds
 * none is gone. The group's own label counts, so "openrouter qwen" works.
 * Options in a group with no label (like "Automatic") are matched on
 * their own.
 */
export function filterModelGroups<T extends { label: string; id?: string }>(
    groups: ModelGroup<T>[],
    query: string,
): ModelGroup<T>[] {
    const words = searchWords(query);
    if (words.length === 0) return groups;

    return groups
        .map((group) => ({
            ...group,
            options: group.options.filter((o) =>
                matchesModel(words, group.label ?? '', o.label, o.id ?? ''),
            ),
        }))
        .filter((group) => group.options.length > 0);
}

/** Models across every group, for deciding whether a list needs a search. */
export function countModels<T>(groups: ModelGroup<T>[]): number {
    return groups.reduce((sum, group) => sum + group.options.length, 0);
}
