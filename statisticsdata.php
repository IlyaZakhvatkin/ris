<?php

namespace Gorobmen\Balance\Services;

use Bitrix\Iblock\SectionTable;
use Bitrix\Main\IO\Directory;
use Bitrix\Main\Loader;
use CIBlockElement;
use DateTime;
use Gorobmen\Feeds\ObjStatisticTable;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

class StatisticsData
{
    private string $dateStart = '01.01.2000';
    private string $dateEnd = '01.01.2035';
    private array $arCell = [];

    private array $arCollReclam = [
        'OBJ_BASE' => ['G', 'H'],
        'OBJ_CIAN' => ['I', 'J'],
        'OBJ_CIAN_ST' => ['K', 'L'],
        'OBJ_CIAN_PR' => ['M', 'N'],
        'OBJ_CIAN_TOP' => ['O', 'P'],
        'CIAN_AUCTION' => ['Q', 'R'],
        'OBJ_AVITO' => ['S', 'T'],
        'OBJ_YANDEX' => ['U', 'V'],
        'OBJ_YANDEX_PROMO' => ['W', 'X'],
        'OBJ_YANDEX_RAISE' => ['Y', 'Z'],
        'OBJ_YANDEX_PR' => ['AA', 'AB'],
        'OBJ_YANDEX3D' => ['AC', 'AD'],
        'OBJ_YANDEX3D_PROMO' => ['AE', 'AF'],
        'OBJ_YANDEX3D_RAISE' => ['AG', 'AH'],
        'OBJ_YANDEX3D_PR' => ['AI', 'AJ'],
        'OBJ_DK' => ['AK', 'AL'],
        'OBJ_DK_EXP' => ['AM', 'AN'],
        'OBJ_DK_PR' => ['AO', 'AP'],
        'OBJ_DK_TOP' => ['AQ', 'AR'],
        'ALL' => ['AS'],
    ];

    public function __construct()
    {
        Loader::includeModule('iblock');
        Loader::includeModule('gorobmen.feeds');
    }

    /**
     * Генерация Excel-файла со статистикой
     */
    public function getExcel(array $arData = []): array
    {
        require_once($_SERVER['DOCUMENT_ROOT'] . '/local/vendor/autoload.php');

        $filter = $arData['arFilter'] ?? [];
        $row = empty($arData['row']) ? 3 : (int)$arData['row'];

        $infile = $_SERVER['DOCUMENT_ROOT'] . '/local/modules/gorobmen.feeds/shablon.xlsx';
        $outDir = '/upload/statistic/';
        $outfile = $outDir . 'statistics' . date('dmYHis') . '.xlsx';

        $this->cleanOutDirectory($_SERVER['DOCUMENT_ROOT'] . $outDir);

        $this->arCell = [];
        $arDbData = [];
        $arObjID = [];
        $dateWarning = false;

        if (empty($filter['dateStart'])) {
            $filter['dateStart'] = date('d.m.Y', mktime(0, 0, 0, (int)date('m') - 3, 1));
        } else {
            $obDateCur = new DateTime();
            $obDateStart = new DateTime($filter['dateStart']);
            $diff = $obDateCur->diff($obDateStart);
            $diffMonth = ($diff->y * 12) + $diff->m;

            if ($diff->invert === 1 && $diffMonth > 3) {
                $filter['dateStart'] = date('d.m.Y', mktime(0, 0, 0, (int)date('m') - 3, 1));
                $dateWarning = 'Начало периода выгрузки было изменено на ' . $filter['dateStart'] . ', т.к. Начало периода не должно быть более 3 месяцев от текущей даты!';
            }
        }

        $spreadsheet = IOFactory::load($infile);
        $sheetData = $spreadsheet->getActiveSheet()->toArray(null, true, true, true);
        foreach ($sheetData[1] as $key => $val) {
            $this->arCell[$row][$key] = 0;
        }

        $sheetTitle = 'Все даты';
        if (!empty($filter['dateStart'])) {
            $this->dateStart = $filter['dateStart'];
            unset($filter['dateStart']);
            $sheetTitle = $this->dateStart;
        }
        if (!empty($filter['dateEnd'])) {
            $this->dateEnd = $filter['dateEnd'];
            unset($filter['dateEnd']);
            $sheetTitle .= ' - ' . $this->dateEnd;
        }

        $rs = ObjStatisticTable::GetList(['filter' => $filter, 'order' => ['OBJ_ID' => 'DESC']]);
        while ($ar = $rs->fetch()) {
            if ($this->statisticPrice($row, $ar)) {
                $arObjID[] = $ar['OBJ_ID'];

                $rsb = ObjStatisticTable::getUser($ar['OBJ_RSB']);
                $this->arCell[$row]['A'] = trim($rsb['LAST_NAME'] . ' ' . $rsb['NAME'] . ' ' . $rsb['SECOND_NAME']);

                $realt = ObjStatisticTable::getUser($ar['OBJ_RIELTOR']);
                $this->arCell[$row]['B'] = trim($realt['LAST_NAME'] . ' ' . $realt['NAME'] . ' ' . $realt['SECOND_NAME']);

                $this->arCell[$row]['C'] = $ar['OBJ_ID'];
                $arDbData[] = $ar;
                $row++;
            }
        }

        if (!empty($arDbData)) {
            $arSection = $this->getSectionsMap();

            $rsObj = CIBlockElement::GetList(
                [],
                ['IBLOCK_ID' => 21, 'ID' => $arObjID],
                false,
                false,
                ['ID', 'IBLOCK_ID', 'IBLOCK_SECTION_ID', 'PROPERTY_ALL_TYPESDELKI', 'PROPERTY_ADRES_MAP_ASOFT', 'PROPERTY_ALL_SPEC_ADDRESS']
            );

            while ($arObj = $rsObj->Fetch()) {
                $cellKey = $this->searchCellKey($arObj['ID']);
                if ($cellKey !== false) {
                    $this->arCell[$cellKey]['D'] = $arSection[$arObj['IBLOCK_SECTION_ID']] ?? '';
                    $arAddr = json_decode((string)$arObj['PROPERTY_ADRES_MAP_ASOFT_VALUE'], true);

                    if (!empty($arObj['PROPERTY_ALL_SPEC_ADDRESS_VALUE'])) {
                        $country = empty($arAddr['country']) ? 'Россия,' : $arAddr['country'] . ',';
                        $strAddress = str_replace($country, '', $arObj['PROPERTY_ALL_SPEC_ADDRESS_VALUE']);
                    } elseif (!empty($arAddr) && is_array($arAddr)) {
                        unset($arAddr['country']);
                        $strAddress = implode(', ', $arAddr);
                    } else {
                        $strAddress = '';
                    }

                    $this->arCell[$cellKey]['E'] = $strAddress;
                    $this->arCell[$cellKey]['F'] = $arObj['PROPERTY_ALL_TYPESDELKI_VALUE'];
                }
            }

            $sheet = $spreadsheet->setActiveSheetIndex(0)->setTitle($sheetTitle);
            $styleBorders = [
                'borders' => [
                    'allBorders' => [
                        'borderStyle' => Border::BORDER_THIN,
                        'color' => ['rgb' => '000000'],
                    ],
                ],
            ];
            $sheet->getColumnDimension('D')->setAutoSize(true);

            foreach ($this->arCell as $rw => $cell) {
                $sheet->getStyle('A' . $rw . ':AS' . $rw)->applyFromArray($styleBorders);
                foreach ($cell as $key => $data) {
                    if (!empty($rw) && !empty($key)) {
                        $sheet->setCellValue($key . $rw, $data);
                    }
                }
            }

            $writer = new Xlsx($spreadsheet);
            $writer->save($_SERVER['DOCUMENT_ROOT'] . $outfile);

            return [
                'link' => 'https://' . SITE_SERVER_NAME . $outfile,
                'out' => $outfile,
                'dateWarning' => $dateWarning,
            ];
        }

        if ($row > 3) {
            return [
                'link' => 'https://' . SITE_SERVER_NAME . $outfile,
                'out' => $outfile,
                'dateWarning' => $dateWarning,
            ];
        }

        return [
            'warning' => 'Нет объектов для выгрузки за выбранный период',
            'dateWarning' => $dateWarning,
        ];
    }

    /**
     * Получение данных для графиков
     */
    public function getDataChart(array $arData = []): array
    {
        $filter = $arData['arFilter'] ?? [];
        $arOut = [];
        $arTmpOutObj = [
            'obj'    => '',
            'reclam' => [
                'cian'     => 0,
                'avito'    => 0,
                'yandex'   => 0,
                'yandex3d' => 0,
                'domclick' => 0,
            ],
        ];
        $arObjID = [];
        $arDbData = [];

        $this->dateStart = date('d.m.Y', mktime(0, 0, 0, (int)date('m') - 3, 1));
        $this->dateEnd = date('d.m.Y');

        if (!empty($filter['dateStart'])) {
            $obDateCur = new DateTime();
            $obDateStart = new DateTime($filter['dateStart']);
            $diff = $obDateCur->diff($obDateStart);
            $diffMonth = ($diff->y * 12) + $diff->m;

            if ($diff->invert === 1 && $diffMonth > 3) {
                $arOut['dateWarning'] = 'Начало периода выгрузки было изменено на ' . $this->dateStart . ', т.к. Начало периода не должно быть более 3 месяцев от текущей даты!';
            } else {
                $this->dateStart = $filter['dateStart'];
            }
        }

        if (!empty($filter['dateEnd'])) {
            $this->dateEnd = $filter['dateEnd'];
        }

        unset($filter['dateStart'], $filter['dateEnd']);

        $rs = ObjStatisticTable::GetList(['filter' => $filter, 'order' => ['OBJ_ID' => 'DESC']]);
        while ($ar = $rs->fetch()) {
            $arObjID[] = $ar['OBJ_ID'];
            $arDbData[$ar['OBJ_ID']] = $ar;
        }

        if (!empty($arDbData)) {
            $arSection = $this->getSectionsMap();

            $rsObj = CIBlockElement::GetList(
                [],
                ['IBLOCK_ID' => 21, 'ID' => $arObjID],
                false,
                false,
                ['ID', 'IBLOCK_ID', 'IBLOCK_SECTION_ID', 'PROPERTY_ALL_TYPESDELKI', 'PROPERTY_ADRES_MAP_ASOFT']
            );

            while ($arObj = $rsObj->Fetch()) {
                $arOutObj = $arTmpOutObj;
                $arAddr = json_decode((string)$arObj['PROPERTY_ADRES_MAP_ASOFT_VALUE'], true);

                if (is_array($arAddr)) {
                    unset($arAddr['country']);
                    $strAddr = implode(', ', $arAddr);
                } else {
                    $strAddr = '';
                }

                $arOutObj['obj'] = ($arSection[$arObj['IBLOCK_SECTION_ID']] ?? '') . '(' . $arObj['ID'] . ') - ' . $strAddr;

                foreach ($arDbData[$arObj['ID']] as $krec => $vrec) {
                    $arCountPrice = $this->countPrice($vrec);
                    if (!$arCountPrice) {
                        continue;
                    }

                    $platform = null;
                    if (str_contains($krec, 'CIAN')) {
                        $platform = 'cian';
                    } elseif (str_contains($krec, 'AVITO')) {
                        $platform = 'avito';
                    } elseif (str_contains($krec, 'YANDEX3D')) {
                        $platform = 'yandex3d';
                    } elseif (str_contains($krec, 'YANDEX')) {
                        $platform = 'yandex';
                    } elseif (str_contains($krec, 'DK')) {
                        $platform = 'domclick';
                    }

                    if ($platform !== null) {
                        foreach ($arCountPrice as $krecprice => $recPrice) {
                            if (str_contains($krecprice, 'price')) {
                                $arOutObj['reclam'][$platform] += (int)$recPrice;
                            }
                        }
                    }
                }

                if (array_sum($arOutObj['reclam']) > 0) {
                    $arOut[] = $arOutObj;
                }
            }
        }

        return $arOut;
    }

    /** Очищаем директорию от старых файлов выгрузки */
    private function cleanOutDirectory(string $fullPath): void
    {
        $dir = new Directory($fullPath);
        if ($dir->isExists()) {
            foreach ($dir->getChildren() as $file) {
                $file->delete();
            }
        }
    }

    /** Получаем карту разделов инфоблока [ID => NAME] */
    private function getSectionsMap(): array
    {
        $arSection = [];
        $rsSect = SectionTable::getList(['select' => ['ID', 'NAME']]);
        while ($arSect = $rsSect->fetch()) {
            $arSection[$arSect['ID']] = $arSect['NAME'];
        }
        return $arSection;
    }

    /** Ищем номер строки, в которой присутствует ид объекта */
    private function searchCellKey($id)
    {
        foreach ($this->arCell as $row => $cell) {
            if (array_search($id, $cell) !== false) {
                return $row;
            }
        }
        return false;
    }

    /** Заполняем ячейки строки расчетами */
    private function statisticPrice(int $row, array $data): bool
    {
        $priceAll = 0;
        $countData = 0;

        foreach ($data as $index => $datum) {
            if (!isset($this->arCollReclam[$index])) {
                continue;
            }

            $arCountPrice = $this->countPrice($datum);
            if ($arCountPrice) {
                $this->arCell[$row][$this->arCollReclam[$index][0]] = $arCountPrice['count'];
                $this->arCell[$row][$this->arCollReclam[$index][1]] = $arCountPrice['price'];

                if ($index === 'OBJ_CIAN_TOP') {
                    if ($arCountPrice['cian-color-count'] > 0 && isset($this->arCollReclam['CIAN_COLOR'])) {
                        $this->arCell[$row][$this->arCollReclam['CIAN_COLOR'][0]] += $arCountPrice['cian-color-count'];
                    }
                    if ($arCountPrice['cian-color-price'] > 0 && isset($this->arCollReclam['CIAN_COLOR'])) {
                        $this->arCell[$row][$this->arCollReclam['CIAN_COLOR'][1]] += $arCountPrice['cian-color-price'];
                    }
                    if ($arCountPrice['cian-auction-count'] > 0) {
                        $this->arCell[$row][$this->arCollReclam['CIAN_AUCTION'][0]] = ($this->arCell[$row][$this->arCollReclam['CIAN_AUCTION'][0]] ?? 0) + $arCountPrice['cian-auction-count'];
                    }
                    if ($arCountPrice['cian-auction-price'] > 0) {
                        $this->arCell[$row][$this->arCollReclam['CIAN_AUCTION'][1]] = ($this->arCell[$row][$this->arCollReclam['CIAN_AUCTION'][1]] ?? 0) + $arCountPrice['cian-auction-price'];
                    }
                }

                $priceAll += $arCountPrice['price'] + $arCountPrice['cian-color-price'] + $arCountPrice['cian-auction-price'];
                $countData++;
            } else {
                $this->arCell[$row][$this->arCollReclam[$index][0]] = '';
                $this->arCell[$row][$this->arCollReclam[$index][1]] = '';
            }
        }

        if ($countData > 0) {
            $this->arCell[$row][$this->arCollReclam['ALL'][0]] = $priceAll; // всего к оплате
            return true;
        }

        return false;
    }

    /** Количество размещений и сумма */
    private function countPrice($datum = '')
    {
        $out = [
            'count'              => 0,
            'price'              => 0,
            'cian-color-count'   => 0,
            'cian-color-price'   => 0,
            'cian-auction-count' => 0,
            'cian-auction-price' => 0,
        ];

        $countDate = 0;

        if (!empty($datum) && is_string($datum)) {
            $arAll = explode(',', $datum);
            foreach ($arAll as $str) {
                $arStr = explode(':', $str);
                if (!empty($arStr[0]) && $this->compareDate($arStr[0])) {
                    $out['count'] += 1;
                    $out['price'] += (float)($arStr[1] ?? 0);

                    $colorPrice = (float)($arStr[2] ?? 0);
                    if ($colorPrice > 0) {
                        $out['cian-color-count'] += 1;
                        $out['cian-color-price'] += $colorPrice;
                    }

                    $auctionPrice = (float)($arStr[3] ?? 0);
                    if ($auctionPrice > 0) {
                        $out['cian-auction-count'] += 1;
                        $out['cian-auction-price'] += $auctionPrice;
                    }
                    $countDate++;
                }
            }
        }

        return $countDate > 0 ? $out : false;
    }

    /** Сравниваем дату рекламы с диапазоном заданных в фильтре дат */
    private function compareDate($date = false): bool
    {
        if (!$date) {
            return false;
        }

        $timestamp = strtotime((string)$date);
        if ($timestamp) {
            return $timestamp >= strtotime($this->dateStart) && $timestamp <= strtotime($this->dateEnd);
        }

        return false;
    }
}
