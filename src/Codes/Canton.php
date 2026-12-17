<?php

namespace EduKSX\Core\Codes;

/**
 * Kantone der Schweiz mit amtlicher Abkürzung als Wert (DB-Standard E4).
 *
 * @api
 */
enum Canton: string
{
    use CodeList;

    case AG = 'AG';
    case AI = 'AI';
    case AR = 'AR';
    case BE = 'BE';
    case BL = 'BL';
    case BS = 'BS';
    case FR = 'FR';
    case GE = 'GE';
    case GL = 'GL';
    case GR = 'GR';
    case JU = 'JU';
    case LU = 'LU';
    case NE = 'NE';
    case NW = 'NW';
    case OW = 'OW';
    case SG = 'SG';
    case SH = 'SH';
    case SO = 'SO';
    case SZ = 'SZ';
    case TG = 'TG';
    case TI = 'TI';
    case UR = 'UR';
    case VD = 'VD';
    case VS = 'VS';
    case ZG = 'ZG';
    case ZH = 'ZH';

    public function label(): string
    {
        return match ($this) {
            self::AG => 'Aargau',
            self::AI => 'Appenzell Innerrhoden',
            self::AR => 'Appenzell Ausserrhoden',
            self::BE => 'Bern',
            self::BL => 'Basel-Landschaft',
            self::BS => 'Basel-Stadt',
            self::FR => 'Freiburg',
            self::GE => 'Genf',
            self::GL => 'Glarus',
            self::GR => 'Graubünden',
            self::JU => 'Jura',
            self::LU => 'Luzern',
            self::NE => 'Neuenburg',
            self::NW => 'Nidwalden',
            self::OW => 'Obwalden',
            self::SG => 'St. Gallen',
            self::SH => 'Schaffhausen',
            self::SO => 'Solothurn',
            self::SZ => 'Schwyz',
            self::TG => 'Thurgau',
            self::TI => 'Tessin',
            self::UR => 'Uri',
            self::VD => 'Waadt',
            self::VS => 'Wallis',
            self::ZG => 'Zug',
            self::ZH => 'Zürich',
        };
    }
}
