/** Helpers for showing and finding people. */

export function initials(name) {
    if (!name) return '?';
    return name.split(' ').map(w => w[0]).join('').toUpperCase().slice(0, 2);
}

/** Lower-cased, accent-free words: "Núñez, José A" → ["nunez", "jose", "a"]. */
const words = (text) => text
    .normalize('NFD').replace(/\p{M}/gu, '')
    .toLowerCase()
    .split(/[\s,]+/)
    .filter(Boolean);

/**
 * People whose names start with the words typed, in any order ("luc reyes",
 * "Reyes, L"). A single word may also match mid-name, ranked lower. The part of
 * an e-mail address before the "@" counts as a name.
 */
export function searchPeople(people, query, max = Infinity) {
    const terms = words(query);
    const ranked = [[], []];
    for (const person of people) {
        const names = words([
            person.display_name, person.user_login, person.first_name, person.last_name,
            person.user_email?.split('@')[0],
        ].filter(Boolean).join(' '));
        if (terms.every(term => names.some(name => name.startsWith(term)))) {
            ranked[0].push(person);
        } else if (terms.length === 1 && names.some(name => name.includes(terms[0]))) {
            ranked[1].push(person);
        }
    }
    return ranked.flat().slice(0, max);
}
