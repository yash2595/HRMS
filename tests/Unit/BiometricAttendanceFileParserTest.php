<?php

namespace Tests\Unit;

use App\Services\Biometrics\BiometricAttendanceFileParser;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class BiometricAttendanceFileParserTest extends TestCase
{
    public function test_historical_parser_supports_at_least_15465_rows_without_raising_the_ordinary_limit(): void
    {
        $contents = "employee_identifier,timestamp,timezone,event_type,source_record_id\n";
        for ($row = 1; $row <= 15465; $row++) {
            $contents .= 'TEST-EMP-001,2026-11-20 09:'.str_pad((string) ($row % 60), 2, '0', STR_PAD_LEFT).':00,Asia/Kolkata,0,SYNTH-'.$row."\n";
        }
        $file = UploadedFile::fake()->createWithContent('synthetic-history.csv', $contents);
        $parser = app(BiometricAttendanceFileParser::class);

        $this->assertCount(15465, $parser->parseHistorical($file));

        try {
            $parser->parse($file);
            $this->fail('The ordinary attendance importer must retain its 500-row limit.');
        } catch (ValidationException) {
            $this->addToAssertionCount(1);
        }
    }

    public function test_historical_parser_keeps_unknown_device_export_formats_blocked(): void
    {
        $file = UploadedFile::fake()->createWithContent('synthetic-device-export.dat', "not a supported import format\n");

        $this->expectException(ValidationException::class);
        app(BiometricAttendanceFileParser::class)->parseHistorical($file);
    }
}
