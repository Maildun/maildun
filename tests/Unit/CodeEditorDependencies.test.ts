import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';

/**
 * CodeMirror compares extensions with instanceof, so a second locked copy of
 * one of these packages crashes every code editor when it opens.
 */
const singletonPackages = [
    '@codemirror/language',
    '@codemirror/state',
    '@codemirror/view',
    '@lezer/common',
];

test('the lockfile resolves one version of each package the code editor shares', () => {
    const lockfile = readFileSync(
        new URL('../../pnpm-lock.yaml', import.meta.url),
        'utf8',
    );

    for (const name of singletonPackages) {
        const versions = new Set(
            [...lockfile.matchAll(/^ {2}'(@[^@']+)@([^'(]+)/gm)]
                .filter(([, lockedName]) => lockedName === name)
                .map(([, , version]) => version),
        );

        assert.equal(
            versions.size,
            1,
            `${name} is locked at: ${[...versions].join(', ') || 'none'}`,
        );
    }
});
