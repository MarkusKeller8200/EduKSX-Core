<?php

namespace EduKSX\Core\Spreadsheet;

/**
 * ZIP-Archiv nur im Arbeitsspeicher (#572, aus der EduKSX-Registry): `ZipArchive` schreibt immer eine Datei, und mit ihr läge ein Export
 * mit Personendaten kurz unverschlüsselt auf der Platte. Kein ZIP64; die Grösse begrenzt {@see SpreadsheetWriter}.
 *
 * @internal
 */
final class MemoryZip
{
    /** Bit 11: Dateinamen in UTF-8 */
    private const FLAGS = 0x0800;

    /** Feste Zeit (1.1.1980): Die Datei verrät nicht, wann sie entstanden ist */
    private const DATE = 0x21;

    private string $data = '';

    private string $directory = '';

    private int $count = 0;

    public function add(string $name, string $content): void
    {
        $crc = crc32($content);
        $size = strlen($content);
        $packed = function_exists('gzdeflate') ? gzdeflate($content, 6) : false;
        $method = $packed === false ? 0 : 8;
        $packed = $packed === false ? $content : $packed;
        $head = pack('vvvvvVVVvv', 20, self::FLAGS, $method, 0, self::DATE, $crc, strlen($packed), $size, strlen($name), 0);
        $this->directory .= pack('Vv', 0x02014B50, 20).$head.pack('vvvVV', 0, 0, 0, 0, strlen($this->data)).$name;
        $this->data .= pack('V', 0x04034B50).$head.$name.$packed;
        $this->count++;
    }

    public function bytes(): string
    {
        return $this->data.$this->directory
            .pack('VvvvvVVv', 0x06054B50, 0, 0, $this->count, $this->count, strlen($this->directory), strlen($this->data), 0);
    }
}
