<?php

namespace Gorobmen\Feeds\Controller;

use Bitrix\Iblock\SectionTable;
use Bitrix\Main\Diag\Debug;
use Bitrix\Main\Engine\ActionFilter;
use Bitrix\Main\Engine\Controller;
use Gorobmen\Feeds\ObjStatisticTable;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

class Ajax extends Controller
{
	/** @var array $arCell массив колонок шаблона */
	static $arCell = [];
	/** @var string фильтр дата начала d.m.Y */
	static $date_start = '01.01.2000';
	/** @var string фильтр дата окончания d.m.Y */
	static $date_end = '01.01.2035';
	/** @var array соответствие колонок рекламным пллощадкам */
	static $arCollReclam = [
		'OBJ_BASE' => ['G', 'H'],
		'OBJ_CIAN' => ['I', 'J'],
		'OBJ_CIAN_PR' => ['K', 'L'],
		'OBJ_CIAN_TOP' => ['M', 'N'],
		'CIAN_COLOR' => ['O', 'P'],
		'CIAN_AUCTION' => ['Q', 'R'],
		'OBJ_AVITO' => ['S', 'T'],
		'OBJ_YANDEX' => ['U', 'V'],
		'OBJ_YANDEX_PROMO' => ['W', 'X'],
		'OBJ_YANDEX_RAISE' => ['Y', 'Z'],
		'OBJ_YANDEX_PR' => ['AA', 'AB'],
		'OBJ_DK' => ['AC', 'AD'],
		'OBJ_DK_EXP' => ['AE', 'AF'],
		'OBJ_DK_PR' => ['AG', 'AH'],
		'OBJ_DK_TOP' => ['AI', 'AJ'],
		'ALL' => ['AK'],
	];

    protected function getDefaultPreFilters()
    {
        return [
            new ActionFilter\Authentication(true),
            new ActionFilter\Csrf(),
            new ActionFilter\HttpMethod([
                ActionFilter\HttpMethod::METHOD_POST,
            ]),
        ];
    }

    public function configureActions()
    {
        return [];
    }

	/** Выгружаем статистику в Excel */
	public static function outExcelAction($filter = [])
	{
		require_once($_SERVER["DOCUMENT_ROOT"].'/local/vendor/autoload.php');

		/** @var string $infile путь до файла с шаблоном*/
		$infile = $_SERVER['DOCUMENT_ROOT'].'/local/modules/gorobmen.feeds/shablon.xlsx';
		/** @var string $outfile путь до исходящего файла */
		$outfile = $_SERVER['DOCUMENT_ROOT'].'/upload/statistic/statistic.xlsx';
		/** @var array $arData массив элементов таблицы бд статистики */
		$arData = [];
		/** @var array $arObjID массив ид выбранных объектов */
		$arObjID = [];
		/** @var array $arSection массив разделов объектов [ид]=>название */
		$arSection = [];
		/** @var integer $row с какой строки начинать вставку данных */
		$row = 3;
		/** @var string $xlsData данне прямого ввода php://output */
		$xlsData = '';
		/** @var array $arTextColl массив колонок, не учавствующих в расчетах */
		$arTextColl = ['A', 'B', 'C', 'D', 'E', 'F'];

		if(file_exists($outfile))
			unlink($outfile);

		$spreadsheet = IOFactory::load($infile);
		$sheetData = $spreadsheet->getActiveSheet()->toArray(null, true, true, true);
		foreach ($sheetData[1] as $key=>$val){
			self::$arCell[$row][$key] = 0;
		}

		$sheetTitle = 'Все даты';
		// переносим фильтр по датам в переменные и удаляем их из общего фильтра
		if(!empty($filter['dateStart'])){
			self::$date_start = $filter['dateStart'];
			unset($filter['dateStart']);
			$sheetTitle = self::$date_start;
		}
		if(!empty($filter['dateEnd'])){
			self::$date_end = $filter['dateEnd'];
			unset($filter['dateEnd']);
			$sheetTitle .= ' - '.self::$date_end;
		}

		$rs = ObjStatisticTable::GetList(["filter" => $filter, 'limit' => 10000, 'order' => ['OBJ_ID' => 'DESC']]);
		while ($ar=$rs->fetch()){
			$arObjID[] = $ar['OBJ_ID'];
			$rsb = ObjStatisticTable::getUser($ar['OBJ_RSB']);
			self::$arCell[$row]['A'] = $rsb['LAST_NAME'].' '.$rsb['NAME'].' '.$rsb['SECOND_NAME'];
			$realt = ObjStatisticTable::getUser($ar['OBJ_RIELTOR']);
			self::$arCell[$row]['B'] = $realt['LAST_NAME'].' '.$realt['NAME'].' '.$realt['SECOND_NAME'];
			self::$arCell[$row]['C'] = $ar['OBJ_ID'];
			// заполняем массив колонок $arCell размещением и стоимостью
			self::statisticPrice($row, $ar);
			$arData[] = $ar;
			$row++;
		}
		if(!empty($arData)) {
			// выбираем названия разделов
			$rsSect = SectionTable::getList([
				'select'=>['ID', 'NAME']
			]);
			while($arSect = $rsSect->fetch()){
				$arSection[$arSect['ID']] = $arSect['NAME'];
			}
			// выбираем объекты
			$rsObj = \CIBlockElement::GetList([], ['IBLOCK_ID'=>21, 'ID'=>$arObjID], false, false,
				['ID', 'IBLOCK_ID', 'IBLOCK_SECTION_ID', 'PROPERTY_ALL_TYPESDELKI', 'PROPERTY_ADRES_MAP_ASOFT']);
			while($arObj = $rsObj->Fetch()){
				if($cell_key = self::searchCellKey($arObj['ID'])){
					self::$arCell[$cell_key]['D'] = $arSection[$arObj['IBLOCK_SECTION_ID']];
					$arAddr = json_decode($arObj['PROPERTY_ADRES_MAP_ASOFT_VALUE'], true);
					unset($arAddr['country']);
					self::$arCell[$cell_key]['E'] = implode(', ', $arAddr);
					self::$arCell[$cell_key]['F'] = $arObj['PROPERTY_ALL_TYPESDELKI_VALUE'];
				}
			}

			$sheet = $spreadsheet -> setActiveSheetIndex(0)->setTitle($sheetTitle);
			$styleBorders = array(
				'borders' => array(
					'outline' => array(
						'borderStyle' => Border::BORDER_THIN,
						'color' => array('rgb' => '000000'),
					)
				)
			);
			$sheet->getColumnDimension('D')->setAutoSize(true);

			foreach (self::$arCell as $row => $cell) {
				foreach ($cell as $key => $data) {
					if(!empty($row) && !empty($key)) {
						$sheet -> getStyle($key . $row) -> applyFromArray($styleBorders);
						$sheet -> setCellValue($key . $row, $data);
					}
				}
			}
			// отдаем таблицу на сохранение
			$writer = new Xlsx($spreadsheet);
			ob_start();
			$writer -> save('php://output');
			$xlsData = ob_get_contents();
			ob_end_clean();
			return ['out' => 'data:application/vnd.openxmlformats-officedocument.spreadsheetml.sheet;base64,'
				.base64_encode($xlsData)];
		}else{
			return ['warning' => 'Нет объектов для выгрузки'];
		}

		//throw new SystemException("Ошибка");
		return $filter;
		//
	}

	/** Ищем номер строки, в которой присутствует ид объекта */
	private static function searchCellKey($id)
	{
		foreach (self::$arCell as $row => $cell) {
			if(array_search($id, $cell))
				return $row;
		}
		return false;
	}

	/** заполняем ячейки строки расчетами */
    function statisticPrice($row, $data)
	{
		$price_all = 0;
		foreach ($data as $index => $datum) {
			$arCountPrice = self::countPrice($datum);
			self::$arCell[$row][self::$arCollReclam[$index][0]] = $arCountPrice['count']; // количество размещений
			self::$arCell[$row][self::$arCollReclam[$index][1]] = $arCountPrice['price']; // стоимость
			self::$arCell[$row][self::$arCollReclam['CIAN_COLOR'][0]] = $arCountPrice['cian-color-count']; // выделение
			// цветом циан
			self::$arCell[$row][self::$arCollReclam['CIAN_COLOR'][1]] = $arCountPrice['cian-color-price']; // выделение цветом
			// циан
			self::$arCell[$row][self::$arCollReclam['CIAN_AUCTION'][0]] = $arCountPrice['cian-auction-count']; // аукцион циан
			self::$arCell[$row][self::$arCollReclam['CIAN_AUCTION'][1]] = $arCountPrice['cian-auction-price']; // аукцион циан
			$price_all += $arCountPrice['price'] + $arCountPrice['cian-color-price'] + $arCountPrice['cian-auction-price'];
		}
		self::$arCell[$row][self::$arCollReclam['ALL'][0]] = $price_all; // всего к оплате

		return true;
	}

	/** количество размещений и сумма */
	function countPrice($datum=[])
	{
		$out = [
			'count'=>'0',
			'price'=>'0',
			'cian-color-count'=>'0',
			'cian-color-price'=>'0',
			'cian-auction-count'=>'0',
			'cian-auction-price'=>'0'
		];
		if(!empty($datum)){
			$arAll = explode(',', $datum);
			foreach ($arAll as $str){
				$arStr = explode(':', $str);
				if(self::compareDate($arStr[0])) {
					$out['count'] += 1;
					$out['price'] += $arStr[1];
					if($arStr[2]>0){
						$out['cian-color-count'] += 1;
						$out['cian-color-price'] += $arStr[2];
					}
					if($arStr[3]>0){
						$out['cian-auction-count'] += 1;
						$out['cian-auction-price'] += $arStr[3];
					}
				}
			}
		}

		return $out;
	}

	/** Сравниваем дату рекламы с диапозоном заданных в фильтре дат */
	public static function compareDate($date = false)
	{
		$date = strtotime($date);

		if($date){
			if($date >= strtotime(self::$date_start) && $date <= strtotime(self::$date_end))
				return true;
		}
		return false;
	}

	/** Выгражаем данные для построения диаграмм статистики */
	public function renderDiagStaticAction($filter=[]){
		$arOut = []; // массив объектов с ценами за рекламу
		$arTmpOutObj = ['obj', 'reclam'=>[
				'cian'=> 0,
				'avito'=> 0,
				'yandex'=> 0,
				'domclick'=> 0
			]];
		$arObjID = [];
		$arData = [];
		self::$date_start = date('d.m.Y', mktime(0, 0, 0, date('m') - 3, 1));
		self::$date_end = date('d.m.Y');

		$rsb = ObjStatisticTable::getUser($filter['rsb']);
		$fio = $rsb['LAST_NAME'].' '.$rsb['NAME'].' '.$rsb['SECOND_NAME'];

		// сравниваем дату фильтра старт и self::start и переносим фильтр по датам в переменные
		$obDateCur = new \DateTime();
		$obDateStart = new \DateTime($filter['dateStart']);
		$diffMonth = $obDateCur->diff($obDateStart)->m;

		if(!empty($filter['dateStart'])){
			if($diffMonth > 3){
				$arOut['dateWarning'] = 'Начало периода выгрузки было изменено на '.self::$date_start.', т.к. Начало периода не должно быть более 3 месяцев от текущей даты!';
			}else {
				self::$date_start = $filter['dateStart'];
			}
		}
		if(!empty($filter['dateEnd'])){
			self::$date_end = $filter['dateEnd'];
		}

		$arFilter = (!empty($filter['rsb'])) ? ['OBJ_RIELTOR'=>$filter['rsb']] : [];
		if(!empty($arFilter)){
			$by = $order = false;
			$status = \CUser::GetList($by, $order, ["ID" => $filter['rsb']], ["SELECT" => ["UF_USER_STATUS"]])->Fetch()["UF_USER_STATUS"];
			if($status == 146)
				$arFilter = ['OBJ_RSB'=>$filter['rsb']];
		}
		$rs = ObjStatisticTable::GetList(["filter" => $arFilter, 'order' => ['OBJ_ID' => 'DESC']]);
		while ($ar=$rs->fetch()){
			$arObjID[] = $ar['OBJ_ID'];
			$arData[$ar['OBJ_ID']] = $ar;
		}
		if(!empty($arData)){
			// выбираем названия разделов
			$rsSect = SectionTable::getList([
				'select'=>['ID', 'NAME']
			]);
			while($arSect = $rsSect->fetch()){
				$arSection[$arSect['ID']] = $arSect['NAME'];
			}
			// выбираем объекты
			$rsObj = \CIBlockElement::GetList([], ['IBLOCK_ID'=>21, 'ID'=>$arObjID], false, false,
				['ID', 'IBLOCK_ID', 'IBLOCK_SECTION_ID', 'PROPERTY_ALL_TYPESDELKI', 'PROPERTY_ADRES_MAP_ASOFT']);
			while($arObj = $rsObj->Fetch()){
				$arOutObj = $arTmpOutObj;
				$arAddr = json_decode($arObj['PROPERTY_ADRES_MAP_ASOFT_VALUE'], true);
				unset($arAddr['country']);
				//$arOutObj['obj'] = $arSection[$arObj['IBLOCK_SECTION_ID']].' ('.$filter['rsb'].' '.$fio.') - '.implode(', ', $arAddr);
				$str_addr = (!empty($arAddr) && is_array($arAddr)) ? implode(', ', $arAddr) : '';
				$arOutObj['obj'] = $arSection[$arObj['IBLOCK_SECTION_ID']].'('.$arObj['ID'].') - '.$str_addr;
				// считаем рекламу
				foreach ($arData[$arObj['ID']] as $krec=>$vrec){
					$arCountPrice = []; $krecprice = false; $rec_price = false;
					if(str_contains($krec, 'CIAN')){
						$arCountPrice = $this->countPrice($arData[$arObj['ID']][$krec]);
						foreach ($arCountPrice as $krecprice=>$rec_price){
							if(str_contains($krecprice, 'price')){
								$arOutObj['reclam']['cian'] += (int)$arCountPrice[$krecprice];
							}
						}
					}
					if(str_contains($krec, 'AVITO')){
						$arCountPrice = $this->countPrice($arData[$arObj['ID']][$krec]);
						foreach ($arCountPrice as $krecprice=>$rec_price){
							if(str_contains($krecprice, 'price')){
								$arOutObj['reclam']['avito'] += (int)$arCountPrice[$krecprice];
							}
						}
					}
					if(str_contains($krec, 'YANDEX')){
						$arCountPrice = $this->countPrice($arData[$arObj['ID']][$krec]);
						foreach ($arCountPrice as $krecprice=>$rec_price){
							if(str_contains($krecprice, 'price')){
								$arOutObj['reclam']['yandex'] += (int)$arCountPrice[$krecprice];
							}
						}
					}
					if(str_contains($krec, 'DK')){
						$arCountPrice = $this->countPrice($arData[$arObj['ID']][$krec]);
						foreach ($arCountPrice as $krecprice=>$rec_price){
							if(str_contains($krecprice, 'price')){
								$arOutObj['reclam']['domclick'] += (int)$arCountPrice[$krecprice];
							}
						}
					}
				}
				if($arOutObj['reclam']['cian'] > 0 || $arOutObj['reclam']['avito'] > 0 || $arOutObj['reclam']['yandex'] > 0
					|| $arOutObj['reclam']['domclick'] > 0) {
					$arOut[] = $arOutObj;
				}
			}
		}

		return $arOut;
	}
}

