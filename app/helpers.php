<?php

use Illuminate\Support\Facades\File;
use MongoDB\BSON\UTCDateTime;

/**
 * "14 March 2026". laravel-mongodb 5 hydrates date fields as Carbon, raw documents carry a UTCDateTime.
 */
function formatDate(UTCDateTime|DateTimeInterface $date): string
{
    if ($date instanceof UTCDateTime) {
        $date = $date->toDateTime();
    }

    return $date->format('j F Y');
}

/**
 * The file names in a directory.
 *
 * @return list<string>
 */
function getMedias(string $img_path): array
{
    return array_map(fn ($file) => $file->getFilename(), File::files($img_path));
}

/**
 * "14-03-2026 10:00:00", in the server's time zone.
 */
function fixDate(UTCDateTime|DateTimeInterface $DB_value): string
{
    $timestamp = $DB_value instanceof UTCDateTime
        ? $DB_value->toDateTime()->getTimestamp()
        : $DB_value->getTimestamp();

    return date('d-m-Y H:i:s', $timestamp);
}
