<?php

namespace App\Enums;

enum CaExportFormat: string
{
    case Xlsx = 'xlsx';
    case TallyXml = 'tally_xml';
    case Csv = 'csv';
}
