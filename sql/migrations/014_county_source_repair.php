<?php
declare(strict_types=1);

/*
 * From Nov 22, storing a home's county record could make "county" its listing source when the
 * home had come from Homes.com or been entered by hand. Its Homes.com price updates then stopped
 * applying, and the home was counted as a county sales-list row. Only those two sources could be
 * replaced, so each such home gets back the one it had: Homes.com when it carries Homes.com
 * evidence, otherwise "entered by hand". Rows the county sales lists created themselves keep
 * "county" (their source_id starts with the county prefix, e.g. "ffx:").
 */

use App\Db;
use App\Migrator;

return static function (Migrator $m): void {
    $county = "source_id REGEXP '^(ffx|arl|dc|md|lee|mdc):'";
    Db::run("UPDATE properties SET source = 'homes'
             WHERE source = 'county' AND NOT ($county) AND JSON_EXTRACT(COALESCE(details, JSON_OBJECT()), '$.homes') IS NOT NULL");
    Db::run("UPDATE properties SET source = 'manual'
             WHERE source = 'county' AND (source_id IS NULL OR NOT ($county))");
};
