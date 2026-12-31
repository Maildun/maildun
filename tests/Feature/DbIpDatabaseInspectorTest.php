<?php

use App\Services\DbIpDatabaseInspector;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;

/**
 * Writes the smallest MaxMind DB the reader accepts: one search tree node with
 * no data, and metadata whose build_epoch is the given big-endian unsigned
 * integer.
 */
function writeDbIpDatabaseBuiltAt(string $buildEpochBytes): string
{
    $string = fn (string $value): string => chr(0x40 | strlen($value)).$value;
    $uint16 = fn (int $value): string => chr(0xA0 | 2).pack('n', $value);
    $uint32 = fn (int $value): string => chr(0xC0 | 4).pack('N', $value);
    $uint64 = fn (string $bytes): string => chr(strlen($bytes)).chr(2).$bytes;
    $emptyMap = chr(0xE0);
    $emptyArray = chr(0).chr(4);

    $metadata = chr(0xE0 | 9)
        .$string('binary_format_major_version').$uint16(2)
        .$string('binary_format_minor_version').$uint16(0)
        .$string('build_epoch').$uint64($buildEpochBytes)
        .$string('database_type').$string('DBIP-City-Lite')
        .$string('description').$emptyMap
        .$string('ip_version').$uint16(4)
        .$string('languages').$emptyArray
        .$string('node_count').$uint32(1)
        .$string('record_size').$uint16(24);

    $emptySearchTreeNode = "\x00\x00\x01\x00\x00\x01";
    $dataSectionSeparator = str_repeat("\x00", 16);

    $directory = storage_path('framework/testing/dbip-'.Str::uuid());
    File::ensureDirectoryExists($directory);
    $path = $directory.'/dbip-city-lite.mmdb';
    File::put($path, $emptySearchTreeNode.$dataSectionSeparator."\xAB\xCD\xEFMaxMind.com".$metadata);

    return $path;
}

test('it reports the month a database was built', function () {
    $path = writeDbIpDatabaseBuiltAt(pack('N', 1788220800));

    try {
        expect((new DbIpDatabaseInspector)->releaseMonth($path))->toBe('2026-09');
    } finally {
        File::deleteDirectory(dirname($path));
    }
});

test('it reports no release month when the build epoch is larger than a PHP integer', function () {
    $path = writeDbIpDatabaseBuiltAt(str_repeat("\xFF", 8));

    try {
        expect((new DbIpDatabaseInspector)->releaseMonth($path))->toBeNull();
    } finally {
        File::deleteDirectory(dirname($path));
    }
});
