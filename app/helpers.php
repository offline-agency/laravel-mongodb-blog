<?php

use Illuminate\Support\Facades\File;
use MongoDB\BSON\UTCDateTime;

if (!function_exists('formatDate')) {
    function formatDate(UTCDateTime|DateTimeInterface $date)
    {
        // laravel-mongodb 5 hydrates date fields as Carbon, raw documents carry a UTCDateTime.
        if ($date instanceof UTCDateTime) {
            $date = $date->toDateTime();
        }

        return $date->format('j F Y'); // 28 april 2013 21:58:16
    }
}

if (!function_exists('getMedias')) {
    /**
     * @param $img_path
     * @return array
     */
    function getMedias($img_path)
    {
        $filesInFolder = File::files($img_path);

        $medias = [];
        foreach ($filesInFolder as $path) {
            $file = pathinfo($path);
            $medias [] = $file['basename'];
        }

        return $medias;
    }
}

if (!function_exists('fixDate')) {


    function fixDate(UTCDateTime|DateTimeInterface $DB_value)
    {

        if (!is_null($DB_value)) {
            $DB_value = $DB_value instanceof UTCDateTime
                ? $DB_value->toDateTime()->getTimestamp()
                : $DB_value->getTimestamp();
            $DB_value = date('d-m-Y H:i:s', $DB_value);//DB date
            return $DB_value;
        } else {
            return null;
        }

    }
}
