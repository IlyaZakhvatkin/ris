<?php

namespace Gorobmen\Payment;

use Bitrix\Main\ArgumentNullException;
use CIBlockElement;
use CIBlockSection;
use CUser;
use CUserFieldEnum;
use Dompdf\Dompdf;
use Dompdf\Options;
use Endroid\QrCode\Encoding\Encoding;
use Endroid\QrCode\ErrorCorrectionLevel;
use Endroid\QrCode\Logo\Logo;
use Endroid\QrCode\QrCode;
use Endroid\QrCode\RoundBlockSizeMode;
use Endroid\QrCode\Writer\PngWriter;
use Bitrix\Main\Config\Option;
use Bitrix\Main\Diag\Debug;
use Exception;

class Invoice
{
    /** @var array все свойства модуля */
    var $arOptions = [];

    /** @var array свойства заказа */
    var $arOrder = [];

    /** @var array свойства заказа из json массива */
    var $arOrderJson = [];

    /** @var int скидка на тарифы в процентах */
    var $saleTarif = 0;

    /** @var string шаблон названия файла со счетом */
    var $fileName = '%ORDERID%.pdf';

    /** @var string фио рсб */
    var $fio = '';

    /** @var string id бизнес-единицы */
    var $bizID = '';

    /** @var array фио рсб для qr */
    var $arFio = [];

    /** @var string email рсб */
    var $email = '';

    function __construct($post = [])
    {
        $this->arOptions = Option::getForModule('gorobmen.payment');
        $this->fileName = str_replace('%ORDERID%', md5($post['orderID']), $this->fileName);

        $select = ['ID', 'IBLOCK_ID', 'DATE_CREATE'];
        $filter = ['IBLOCK_ID' => $this->arOptions['payment_ib_order'], 'ID' => $post['orderID']];
        $rs = CIBlockElement::GetList([], $filter, false, false, $select);
        if ($ob = $rs->GetNextElement()) {
            $fields = $ob->GetFields();
            $this->arOrder = $ob->GetProperties();
            $this->arOrder['ID'] = $fields['ID'];
            $this->arOrder['DATE_CREATE'] = date('d.m.Y', strtotime($fields['DATE_CREATE']));
            if (!empty($this->arOrder['ORDER_JSON']['VALUE'])) {
                $this->arOrderJson = json_decode($this->arOrder['ORDER_JSON']['~VALUE'], 1);
            }
        }

        if ($this->arOrder['ORDER_PERIOD_PAY']['VALUE'] > 0 && !empty($this->arOrderJson)) {
            $this->saleTarif = (int)$this->arOrderJson['proc-tarif'];
        }

        $userId = $this->arOrder['ORDER_RSB']['VALUE'];
        $arRSB = CUser::GetByID($userId)->Fetch();
        $this->email = $arRSB['EMAIL'];
        $this->arFio = [$arRSB['LAST_NAME'], $arRSB['NAME'], $arRSB['SECOND_NAME']];

        // Определяем, что будет написано в счете ФИО, Компания кандидата, Название бизнес единицы
        $userGroups = CUser::GetUserGroup($userId);
        if ((in_array(15, $userGroups) && !in_array(11, $userGroups)) && !empty($arRSB['UF_KANDIDAT_AGENTSTVO'])) {
            $this->fio = $arRSB['UF_KANDIDAT_AGENTSTVO'];
        } else {
            if (!empty($this->arOrder['ORDER_BIZ']['VALUE'])) {
                // Битрикс сразу возвращает ID привязанного раздела
                $this->bizID = (int)$this->arOrder['ORDER_BIZ']['VALUE'];
            } else {
                $this->bizID = CIBlockElement::GetList([],
                    ['IBLOCK_ID' => $this->arOptions['payment_ib_biz'], 'PROPERTY_BIZ_REALTOR' => $userId],
                    false, false, ['IBLOCK_SECTION_ID'])->Fetch()['IBLOCK_SECTION_ID'];
            }

            if ((int)$this->bizID > 0) {
                $this->fio = CIBlockSection::GetList([],
                    ['IBLOCK_ID' => $this->arOptions['payment_ib_biz'], 'ID' => $this->bizID],
                    false, ['NAME'])->Fetch()['NAME'];
            } else {
                $this->fio = $arRSB['LAST_NAME'] . ' ' . mb_substr($arRSB['NAME'], 0, 1) . '.';
                if (!empty($arRSB['SECOND_NAME']))
                    $this->fio .= mb_substr($arRSB['SECOND_NAME'], 0, 1) . '.';
            }
        }
//        Debug::writeToFile($this->fio, 'fio', '/local/logs/inv.log');
    }

    /**
     * формируем счет в pdf
     * @return string
     * @throws ArgumentNullException
     */
    function pay()
    {
        $prods = $this->prods();
        $html = $this->html($prods);
        $file = $this->pdf($html);

        if (file_exists($_SERVER['DOCUMENT_ROOT'] . $file)) {
            $res = ['success' => true, 'file' => $file];
        } else {
            $res = ['error' => 'Ошибка при создании счета'];
        }

        return $res;
    }

    /**
     * все товары и услуги заказа
     * @return array
     */
    function prods()
    {
        $prods = [];
        // заказ типа авто
        if ($this->arOrder['ORDER_TYPE']['VALUE_XML_ID'] == 'order_type_auto') {
            if (!empty($this->arOrderJson)) {
                $prods = $this->prodsAvtoJson();
            } else {
                $prods = $this->prodsAvto();
            }
        }
        // заказ типа админ
        if ($this->arOrder['ORDER_TYPE']['VALUE_XML_ID'] == 'order_type_admin' || $this->arOrder['ORDER_TYPE']['VALUE_XML_ID'] == 'order_type_realtor') {
            $prods = $this->prodsAdmin();
        }

        return $prods;
    }

    /**
     * товары и услуги заказа типа Админ
     * @return array
     */
    function prodsAdmin()
    {
        $prods = [];
        $arAdmin = json_decode($this->arOrder['ORDER_ADMIN']['~VALUE'], 1);
        if (!empty($arAdmin['service'])) {
            foreach ($arAdmin['service'] as $ind => $service) {
                if ($service['code'] == 'svg--reklama') {
                    $prodsService = [];

                    $prodsService['name'] = $service['name'] . ' - до ' . $service['date-end'];
                    $prodsService['count'] = $service['count'];
                    $prodsService['unit'] = 'шт.';
                    $prodsService['price'] = $service['allprice'] / $service['count'];
                    $prodsService['code'] = $service['code'];
                    $prodsService['type'] = 'service';

                    $prods[] = $prodsService;
                    unset($arAdmin['service'][$ind]);
                }
            }
        }
        if (!empty($arAdmin['tarif'])) {
            foreach ($arAdmin['tarif'] as $tarif) {
                $prodsTarif = [];
                $prodsTarif['name'] = $tarif['name'] . ' - до ' . $tarif['date-end'];
                $prodsTarif['count'] = $tarif['count'];
                $prodsTarif['unit'] = 'шт.';
                $prodsTarif['price'] = $tarif['allprice'] / $tarif['count'];
                $prodsTarif['type'] = 'tarif';

                $prods[] = $prodsTarif;
            }
        }

        if (!empty($arAdmin['service'])) {
            foreach ($arAdmin['service'] as $service) {
                $name = $service['name'];
                if (!empty($service['date-end']) && strlen($service['date-end']) > 0) {
                    $name .= ' - до ' . $service['date-end'];
                }
                $prodsService = [];
                $prodsService['name'] = $name;
                $prodsService['count'] = $service['count'];
                $prodsService['unit'] = 'шт.';
                $prodsService['price'] = $service['allprice'] / $service['count'];
                $prodsService['code'] = $service['code'];
                $prodsService['type'] = 'service';

                $prods[] = $prodsService;
            }
        }

        return $prods;
    }

    /**
     * товары и услуги заказа типа Авто
     * @return array
     */
    function prodsAvto()
    {
        $prods = [];
        $arTarifID = $this->arOrder['ORDER_TARIF']['VALUE'];
        $arServiceID = $this->arOrder['ORDER_SERVICE']['VALUE'];
        // определяем XML_ID Тип партнера
        $codeTypePartner = $this->typeRSB($this->arOrder['ORDER_RSB']['VALUE']);

        $arServices = [];
        if (!empty($arServiceID)) {
            $rsService = CIBlockElement::GetList([],
                ['IBLOCK_ID' => $this->arOptions['payment_ib_service'], 'ID' => $arServiceID],
                false, false,
                ['ID', 'IBLOCK_ID', 'NAME', 'CODE', 'PROPERTY_*']);
            while ($obService = $rsService->GetNextElement()) {
                $arServiceField = $obService->GetFields();
                $arService = $obService->GetProperties();
                if ($arServiceField['CODE'] == 'svg--reklama') {
                    $prodsService['name'] = $arServiceField['NAME'];
                    $prodsService['count'] = 1;
                    $prodsService['unit'] = 'шт.';
                    $prodsService['price'] = $this->arOrder['ORDER_PRICE_RECLAM']['VALUE'];
                    $prodsService['code'] = $arServiceField['CODE'];
                    $prodsService['type'] = 'service';

                    $prods[] = $prodsService;
                } else {
                    $arServices[] = ['FIELDS' => $arServiceField, 'PROPS' => $arService];
                }
            }
        }

        // тарифы
        if (!empty($arTarifID)) {
            $rsTarif = CIBlockElement::GetList([],
                ['IBLOCK_ID' => $this->arOptions['payment_ib_tarif'], 'ID' => $arTarifID],
                false, false,
                ['ID', 'IBLOCK_ID', 'NAME', 'CODE', 'PROPERTY_TARIF_PRICE']);
            while ($arTarif = $rsTarif->Fetch()) {
                $count = ($arTarif['CODE'] == 'TARIF_REALTOR' && !empty($this->arOrder['ORDER_NUM_AGENT']['VALUE']))
                    ? $this->arOrder['ORDER_NUM_AGENT']['VALUE'] : 1;

                $tprice = $arTarif['PROPERTY_TARIF_PRICE_VALUE'];
                if ($this->arOrder['ORDER_PERIOD_PAY']['VALUE'] > 0) {
                    $tprice = $tprice * $this->arOrder['ORDER_PERIOD_PAY']['VALUE'];
                }
                if ($this->saleTarif > 0) {
                    $tprice = $tprice - ($tprice * $this->saleTarif / 100);
                }
                $prodsTarif['name'] = $arTarif['NAME'] . ' - до ' . $this->arOrder['ORDER_TARIF_END']['VALUE'];
                $prodsTarif['count'] = $count;
                $prodsTarif['unit'] = 'шт.';
                $prodsTarif['price'] = $tprice;
                $prodsTarif['type'] = 'tarif';

                $prods[] = $prodsTarif;
            }
        }
        // услуги
        if (!empty($arServices)) {
            $arServiceCount = [];
            if (!empty($this->arOrder['ORDER_SERVICE_COUNT']['VALUE'])) {
                $arServiceCount = json_decode($this->arOrder['ORDER_SERVICE_COUNT']['~VALUE'], 1);
            }
            $dateNextMonth = date('d.m.Y', strtotime('+1 MONTH', strtotime(date('01.m.Y'))));
            $arProdPeni = [];
            foreach ($arServices as $arServ) {
                $arServiceField = $arServ['FIELDS'];
                $price = 0;
                if ($arServiceField['CODE'] == 'svg--peni') {
                    $arProdPeni['name'] = $arServiceField['NAME'];
                    $arProdPeni['count'] = 1;
                    $arProdPeni['unit'] = 'шт.';
                    $arProdPeni['price'] = $this->arOrder['ORDER_PRICE_PENI']['VALUE'];
                    $arProdPeni['code'] = $arServiceField['CODE'];
                    $arProdPeni['type'] = 'service';
                } else {
                    $arService = $arServ['PROPS'];
                    $count = ($arServiceCount[$arService['SERVICE_CODE_PROP']['VALUE']] > 0) ?
                        $arServiceCount[$arService['SERVICE_CODE_PROP']['VALUE']] : 1;
                    // Цена для Партнеров РИС
                    $codePrice = 'SERVICE_PRICE';
                    // Цена для Партнеров ГорОбмен
                    if ($codeTypePartner == 'partner_gorobmen') {
                        $codePrice = 'SERVICE_PRICE_GOR';
                    }
                    $price = $arService[$codePrice]['VALUE'];
                    $arKeyKontur = ['svg--krsubekt', 'svg--krobject', 'svg--krobjectexp'];
                    if (in_array($arServiceField['CODE'], $arKeyKontur)) {
                        $prodsService['name'] = $arServiceField['NAME'];
                    } else {
                        $prodsService['name'] = $arServiceField['NAME'] . ' - до ' . $dateNextMonth;
                    }
                    $prodsService['count'] = $count;
                    $prodsService['unit'] = 'шт.';
                    $prodsService['price'] = $price;
                    $prodsService['code'] = $arServiceField['CODE'];
                    $prodsService['type'] = 'service';

                    $prods[] = $prodsService;
                }
            }
            if (!empty($arProdPeni)) {
                $prods[] = $arProdPeni;
            }
        }

        return $prods;
    }

    /**
     * товары и услуги заказа типа Авто из статической информации о заказе
     * @return array
     */
    function prodsAvtoJson()
    {
        $prods = [];

        $arService = $this->arOrderJson['service'];
        $arTarif = $this->arOrderJson['tarif'];

        if (!empty($arService['svg--reklama'])) {
            $prodsService['name'] = $arService['svg--reklama']['name'];
            $prodsService['count'] = 1;
            $prodsService['unit'] = 'шт.';
            $prodsService['price'] = $arService['svg--reklama']['price'];
            $prodsService['code'] = 'svg--reklama';
            $prodsService['type'] = 'service';

            $prods[] = $prodsService;
            unset($arService['svg--reklama']);
        }
        // тарифы
        if (!empty($arTarif)) {
            $tarif_period = (int)$this->arOrderJson['tarif-month'];
            $tarif_proc = ((int)$this->arOrderJson['proc-tarif'] > 0) ? (int)$this->arOrderJson['proc-tarif'] : $this->saleTarif;
            foreach ($arTarif as $tarif) {
                $tprice = $tarif['price'];
                if ($tarif_period > 1)
                    $tprice = $tprice * $tarif_period;
                if ($tarif_proc > 0) {
                    $tprice = $tprice - ($tprice * $tarif_proc / 100);
                }
                $prodsTarif['name'] = $tarif['name'] . ' - до ' . $this->arOrder['ORDER_TARIF_END']['VALUE'];
                $prodsTarif['count'] = $tarif['count'];
                $prodsTarif['unit'] = 'шт.';
                $prodsTarif['price'] = $tprice;
                $prodsTarif['type'] = 'tarif';

                $prods[] = $prodsTarif;
            }
        }
        // услуги
        if (!empty($arService)) {
            $dateNextMonth = date('d.m.Y', strtotime('+1 MONTH', strtotime(date('01.m.Y'))));
            foreach ($arService as $keyServ => $arServ) {
                if ($keyServ == 'svg--peni') {
                    $prodsService['name'] = $arServ['name'];
                    $prodsService['count'] = 1;
                } else {
                    $arKeyKontur = ['svg--krsubekt', 'svg--krobject', 'svg--krobjectexp'];
                    if (in_array($keyServ, $arKeyKontur)) {
                        $prodsService['name'] = $arServ['name'];
                    } else {
                        $prodsService['name'] = $arServ['name'] . ' - до ' . $dateNextMonth;
                    }
                    $prodsService['count'] = $arServ['count'];
                }
                $prodsService['unit'] = 'шт.';
                $prodsService['price'] = $arServ['price'];
                $prodsService['code'] = $keyServ;
                $prodsService['type'] = 'service';

                $prods[] = $prodsService;
            }
        }

        return $prods;
    }

    function pdf($html = '')
    {
        $pdfPath = $this->arOptions['payment_invoice_path'];
        $pdfName = $this->fileName;
        if (!is_dir($pdfPath))
            mkdir($_SERVER['DOCUMENT_ROOT'] . $pdfPath);

        $options = new Options();
        $options->set('isRemoteEnabled', true);
        $options->set('chroot', 'upload/invoice/');

        $dompdf = new Dompdf($options);
        $dompdf->setPaper('A4', 'portrait');
        $dompdf->loadHtml($html, 'UTF-8');
        $dompdf->render();

        // Вывод файла в браузер:
        //$dompdf->stream('schet');

        // Или сохранение на сервере:
        $pdf = $dompdf->output();
        file_put_contents($_SERVER['DOCUMENT_ROOT'] . $pdfPath . $pdfName, $pdf);

        return $pdfPath . $pdfName;
    }

    /**
     * html шаблон счета
     * @param array $prods
     * @return string
     * @throws ArgumentNullException
     */
    function html($prods = [])
    {
        $fioRSB = $this->fio;

        $strOrderID = $this->arOrder['ID'];
        if (!empty($this->bizID))
            $strOrderID = $this->bizID . '-' . $this->arOrder['ID'];

        // НДС
        $vat = $this->arOptions["payment_atol_vat"];
        $nds_text = 'НДС не облагается';
        if (!empty($vat) && $vat != 'none') {
            $nds = (int)str_replace('vat', '', $vat);
            $proc = ($nds > 100) ? ($nds - 100) : $nds;
            $nds_text = 'Включая НДС ' . $proc . '%';
        }

        // назначение платежа
        $strPurpose = str_replace(['%RSB%', '%ORDER%', '%NDS%'], [$fioRSB, $strOrderID, $nds_text], $this->arOptions['payment_purpose_order']);
        if (count($prods) == 1 && $prods[0]['code'] == 'svg--obesp') {
            $oferta = '';
            $strPurpose = str_replace(['%RSB%', '%ORDER%', '%OFERTA%', '%MAIL%', '%NDS%'],
                [$fioRSB, $strOrderID, $oferta, $this->email, $nds_text], $this->arOptions['payment_purpose_oferta']);
        }
        $srcSignature = $srcPrinting = false;
        $host = $_ENV['RA_HOST'];
        if (!empty($this->arOptions['payment_invoice_recipient_signature'])) {
            $srcSignature = $host . $this->arOptions['payment_invoice_recipient_signature'];
        }
        if (!empty($this->arOptions['payment_invoice_recipient_printing'])) {
            $srcPrinting = $host . $this->arOptions['payment_invoice_recipient_printing'];
        }
        // ссылка на сгенерированный QR-код
        $linkQR = $host . $this->genQR($strPurpose);
        $html = '
<html>
<head>
	<meta http-equiv="Content-Type" content="text/html; charset=utf-8"/>

	<style type="text/css">
	* {font-family: arial;font-size: 14px;line-height: 14px;}
	table {margin: 0 0 15px 0;width: 100%;border-collapse: collapse;border-spacing: 0;}
	table th {padding: 5px;font-weight: bold;}
	table td {padding: 5px;}
	.header {margin: 0 0 0 0;padding: 0 0 15px 0;font-size: 12px;line-height: 12px;text-align: center;}
	h1 {margin: 0 0 10px 0;padding: 10px 0;font-weight: bold;font-size: 20px; text-align: center;}

	/* Реквизиты банка */
	.details td {padding: 3px 2px;border: 1px solid #000000;font-size: 12px;line-height: 12px;vertical-align: top;}

	/* Поставщик/Покупатель */
	.contract th {padding: 3px 0;vertical-align: top;text-align: left;font-size: 13px;line-height: 15px;}
	.contract td {padding: 3px 0;}

	/* Наименование товара, работ, услуг */
	.list thead, .list tbody  {border: 2px solid #000;}
	.list thead th {padding: 4px 0;border: 1px solid #000;vertical-align: middle;text-align: center;}
	.list tbody td {padding: 0 2px;border: 1px solid #000;vertical-align: middle;font-size: 11px;line-height: 13px;}
	.list tfoot th {padding: 3px 2px;border: none;text-align: right;}

	/* Сумма */
	.total {margin: 0 0 20px 0;padding: 0 0 10px 0;border-bottom: 2px solid #000;}
	.total p {margin: 0;padding: 0;}

	.notes {font-weight: bold; font-style: italic;}

	/* Руководитель */
	.sign {position: relative;}
	.sign table {width: 100%;}
	.sign th {padding: 40px 0 0px 0;text-align: center;}
	.sign td {padding: 0 0 0 0;text-align: center;font-size: 10px;}
	.sign td p {border-top: 1px solid #000;}
	.signature {position: absolute;left: 300px;top: 40px;}
	.printing {position: absolute;left: 210px;top: 10px; width: 200px;}
	.qr {margin: 80px 0 0 0; padding: 0;}
	</style>
</head>
<body>
	<table class="details">
		<tbody>
			<tr>
				<td colspan="2" style="border-bottom: none;">' . $this->arOptions['payment_invoice_bank_name'] . '</td>
				<td>БИК</td>
				<td style="border-bottom: none;">' . $this->arOptions['payment_invoice_bank_bik'] . '</td>
			</tr>
			<tr>
				<td colspan="2" style="border-top: none; font-size: 10px;">Банк получателя</td>
				<td>Сч. №</td>
				<td style="border-top: none;">' . $this->arOptions['payment_invoice_bank_check'] . '</td>
			</tr>
			<tr>
				<td width="25%">ИНН ' . $this->arOptions['payment_invoice_recipient_inn'] . '</td>
				<td width="30%">КПП ' . $this->arOptions['payment_invoice_recipient_kpp'] . '</td>
				<td width="10%" rowspan="3">Сч. №</td>
				<td width="35%" rowspan="3">' . $this->arOptions['payment_invoice_recipient_check'] . '</td>
			</tr>
			<tr>
				<td colspan="2" style="border-bottom: none;">' . $this->arOptions['payment_invoice_recipient_name'] . '</td>
			</tr>
			<tr>
				<td colspan="2" style="border-top: none; font-size: 10px;">Получатель</td>
			</tr>
		</tbody>
	</table>

	<h1>Счет на оплату №' . $strOrderID . ' от ' . $this->arOrder['DATE_CREATE'] . '</h1>

	<table class="contract">
		<tbody>
			<tr>
				<td width="15%">Исполнитель:</td>
				<td width="85%">' . $this->arOptions['payment_invoice_recipient_name'] . ',<br>
				ИНН ' . $this->arOptions['payment_invoice_recipient_inn'] . ', КПП ' . $this->arOptions['payment_invoice_recipient_kpp'] . ', тел.: ' . $this->arOptions['payment_invoice_recipient_phone'] . '</th>
			</tr>
			<tr>
				<td>Заказчик:</td>
				<td>' . $fioRSB . '</td>
			</tr>
		</tbody>
	</table>

	<table class="list">
		<thead>
			<tr>
				<th width="5%">№</th>
				<th width="55%">Товары (работы, услуги)</th>
				<th width="5%">Кол-во</th>
				<th width="5%">Ед.</th>
				<th width="15%">Цена,руб.</th>
				<th width="15%">Сумма,<br>руб.</th>
			</tr>
		</thead>
		<tbody>';

        foreach ($prods as $i => $row) {
            if ($row['price'] == 0) continue;

            $html .= '
			<tr>
				<td align="center">' . (++$i) . '</td>
				<td align="left">' . $row['name'] . '</td>
				<td align="center">' . $row['count'] . '</td>
				<td align="center">' . $row['unit'] . '</td>
				<td align="center">' . $this->format_price($row['price']) . '</td>
				<td align="center">' . $this->format_price((int)$row['price'] * (int)$row['count']) . '</td>
			</tr>';
        }

        $html .= '
		</tbody>
		<tfoot>';
        // итого
        if ($this->arOrder['ORDER_PRICE_BALLS']['VALUE'] > 0 || $this->arOrder['ORDER_PRICE_AVANS']['VALUE'] > 0) {
            $html .= '<tr>
					<th colspan="5">Итого:</th>
					<th>' . $this->format_price($this->arOrder['ORDER_PRICE_SALE']['VALUE']) . ' руб.</th>
				</tr>';
        }
        // оплата авансом
        if ($this->arOrder['ORDER_PRICE_AVANS']['VALUE'] > 0) {
            $html .= '<tr>
					<th colspan="5">Зачет ранее внесенного аванса:</th>
					<th>' . $this->format_price($this->arOrder['ORDER_PRICE_AVANS']['VALUE']) . ' руб.</th>
				</tr>';
        }
        // оплата баллами
        if ($this->arOrder['ORDER_PRICE_BALLS']['VALUE'] > 0) {
            $html .= '<tr>
					<th colspan="5">Скидка:</th>
					<th>' . $this->format_price($this->arOrder['ORDER_PRICE_BALLS']['VALUE']) . ' руб.</th>
				</tr>';
        }

        $html .= '
				<tr>
					<th colspan="5">Итого к оплате:</th>
					<th>' . $this->format_price($this->arOrder['ORDER_PRICE_RUB']['VALUE']) . ' руб.</th>
				</tr>';

        $html .= '<tr>
				<td colspan="4"></td>
				<td colspan="2" align="right">' . $nds_text . '</td>
			</tr>
		</tfoot>
	</table>

	<div class="notes">
		Внимание! При оплате необходимо указать назначение платежа: «' . $strPurpose . '»
	</div>

	<div class="sign">';

        if (!empty($srcSignature)) {
            $html .= '<img class="signature" src="' . $srcSignature . '">';
        }
        if (!empty($srcPrinting)) {
            $html .= '<img class="printing" src="' . $srcPrinting . '">';
        }

        $html .= '
		<table>
			<tbody>
				<tr>
					<th width="30%">' . $this->arOptions['payment_invoice_recipient_job'] . '</th>
					<th width="30%"></th>
					<th width="40%">' . $this->arOptions['payment_invoice_recipient_decode'] . '</th>
				</tr>
				<tr>
					<td><p>должность</p></td>
					<td><p style="margin-left:10px; margin-right:10px;">подпись</p></td>
					<td><p>расшифровка подписи</p></td>
				</tr>
			</tbody>
		</table>
		<div class="qr">
			<img class="imgQR" src="' . $linkQR . '">
		</div>
	</div>
</body>
</html>';

        return $html;
    }

    /**
     * Получаем код Типа партнера
     * @param int $rsbID
     * @return mixed
     */
    function typeRSB($rsbID = 0)
    {
        $arUFTypePartner = [];
        $rsUField = CUserFieldEnum::GetList([], ["USER_FIELD_NAME" => 'UF_TYPE_PARTNER']);
        while ($arUField = $rsUField->Fetch()) {
            $arUFTypePartner[$arUField['ID']] = $arUField;
        }

        $sectID = CIBlockElement::GetList([], ['IBLOCK_ID' => 26, 'PROPERTY_BIZ_REALTOR' => $rsbID],
            false, false, ['IBLOCK_SECTION_ID'])->Fetch()['IBLOCK_SECTION_ID'];
        $typeID = CIBlockSection::GetList([], ['IBLOCK_ID' => 26, 'ID' => $sectID], false, ['ID', 'IBLOCK_ID', 'UF_TYPE_PARTNER'])->Fetch()['UF_TYPE_PARTNER'];

        return $arUFTypePartner[$typeID]['XML_ID'];
    }

    /**
     * Формат цен
     * @param $value
     * @return string
     */
    function format_price($value)
    {
        return number_format($value, 0, '.', ' ');
    }

    /**
     * Генерируем изображение QR-кода
     * @return string Ссылка на изображение QR-кода
     * @throws Exception
     */
    function genQR($purpose = '')
    {
        $res = '';
        $name_img_qr = 'qrcode' . $this->arOrder['ID'] . '.png';
        $link_img_qr = $this->arOptions['payment_invoice_qr'] . $name_img_qr;
        $path_img_qr = $_SERVER['DOCUMENT_ROOT'] . $link_img_qr;
        $sum = $this->arOrder['ORDER_PRICE_RUB']['VALUE'] * 100;
        $path_qr_logo = $_SERVER['DOCUMENT_ROOT'] . $this->arOptions['payment_invoice_qr'] . 'qr-logo.jpg';

        $qr_text = "ST00012|"
            . "NAME={$this->arOptions["payment_invoice_recipient_name"]}|"
            . "PersonalAcc={$this->arOptions["payment_invoice_recipient_check"]}|"
            . "BankName={$this->arOptions["payment_invoice_bank_name"]}|"
            . "BIC={$this->arOptions["payment_invoice_bank_bik"]}|"
            . "CorrespAcc={$this->arOptions["payment_invoice_bank_check"]}|"
            . "KPP={$this->arOptions["payment_invoice_recipient_kpp"]}|"
            . "PayeeINN={$this->arOptions["payment_invoice_recipient_inn"]}|"
            . "Purpose={$purpose}|"
            . "Sum={$sum}|"
            . "PersAcc=0|"
            . "LastName={$this->arFio[0]}|"
            . "FirstName={$this->arFio[1]}|"
            . "MiddleName={$this->arFio[2]}|"
            . "PayerAddress=0";

        if (file_exists($path_img_qr))
            unlink($path_img_qr);

        // Create QR code
        $writer = new PngWriter();
        $qrCode = new QrCode(
            data: $qr_text,
            encoding: new Encoding('UTF-8'),
            errorCorrectionLevel: ErrorCorrectionLevel::Low,
            size: 300,
            margin: 10,
            roundBlockSizeMode: RoundBlockSizeMode::Margin,
        );
        $logo = new Logo(
            path: $path_qr_logo,
            resizeToWidth: 50,
            punchoutBackground: true,
        );
        $result = $writer->write($qrCode, $logo);
        // Save it to a file
        $result->saveToFile($path_img_qr);

        if (file_exists($path_img_qr))
            $res = $link_img_qr;

        return $res;
    }

}
