<?php
/** Запись на сделку в банке */

namespace Gorobmen\Bank\Controller;

use Bitrix\Main\Application;
use Bitrix\Main\DB\SqlHelper;
use Bitrix\Main\Engine\ActionFilter;
use Bitrix\Main\Config\Option;
use Bitrix\Main\Engine\Controller;
use Bitrix\Main\Loader;
use Bitrix\Main\UserConsent\Consent;
use Bitrix\Main\UserTable;
use CIBlockElement;
use CIBlockPropertyEnum;
use Gorobmen\Bank\Services\Bank;

class Create extends Controller
{
    /** @var int ID инфоблока с реестром записей */
    public $IBLOCK_ID_REESTR = 0;

    protected SqlHelper $helper;

    protected function init()
    {
        parent::init();
        Loader::includeModule('iblock');
        $this->IBLOCK_ID_REESTR = Option::get('gorobmen.bank', 'bank_ib_reestr');
        $this->helper = Application::getConnection()->getSqlHelper();
    }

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

    public function saveBookingAction(array $arData)
    {
        global $USER;

        $status_def = '';
        $arStatus = [];
        $rsSt = CIBlockPropertyEnum::GetList([], ["IBLOCK_ID" => $this->IBLOCK_ID_REESTR, 'CODE' => 'BANK_STATUS']);
        while ($arSt = $rsSt->Fetch()) {
            if ($arSt['DEF'] == 'Y')
                $status_def = $arSt['ID'];
            $arStatus[$arSt['ID']] = $arSt;
        }
        $cok_status_def = '';
        $rsCSt = CIBlockPropertyEnum::GetList([], ["IBLOCK_ID" => $this->IBLOCK_ID_REESTR, 'CODE' => 'BANK_COK_STATUS']);
        while ($arCSt = $rsCSt->Fetch()) {
            if ($arCSt['DEF'] == 'Y')
                $cok_status_def = $arCSt['ID'];
        }
        $cok_contract_def = '';
        $rsCont = CIBlockPropertyEnum::GetList([], ["IBLOCK_ID" => $this->IBLOCK_ID_REESTR, 'CODE' => 'BANK_COK_CONTRACT']);
        while ($arCont = $rsCont->Fetch()) {
            if ($arCont['DEF'] == 'Y')
                $cok_contract_def = $arCont['ID'];
        }

        $add = new CIBlockElement();

        $sort_date = $arData['date'] . ' ' . str_replace('.', ':', $this->helper->forSql($arData['time'])) . ':00';
        $arAdd = [
            "MODIFIED_BY" => $USER->GetID(),
            'ACTIVE' => 'Y',
            'NAME' => $this->helper->forSql($arData['user']['lastname']) . ' ' . $this->helper->forSql($arData['user']['name'])
                . ' ' . $this->helper->forSql($arData['user']['surname']),
            "IBLOCK_ID" => $this->IBLOCK_ID_REESTR,
            "PROPERTY_VALUES" => [
                'BANK_PHONE' => $this->helper->forSql($arData['user']['phone']),
                'BANK_EMAIL' => $this->helper->forSql($arData['user']['email']),
                'BANK_CART_NUM' => $this->helper->forSql($arData['user']['rCard']),
                'BANK_ID_USER' => $this->helper->forSql($arData['user']['authUserId']),
                'BANK_REGION' => $this->helper->forSql($arData['region']['regId']),
                'BANK_OFFICE' => $this->helper->forSql($arData['office']['id']),
                'BANK_SERVICES' => json_encode($this->helper->forSql($arData['services']), JSON_UNESCAPED_UNICODE),
                'BANK_DATE' => $this->helper->forSql($arData['date']),
                'BANK_TIME' => $this->helper->forSql($arData['time']),
                'BANK_OBJ_ADDRESS' => $this->helper->forSql($arData['address']),
                'BANK_STATUS' => $status_def,
                'BANK_COMMENT' => $this->helper->forSql($arData['bankComment']),
                'BANK_SORT_DATE' => $sort_date,
                'BANK_COK_STATUS' => $cok_status_def,
                'BANK_COK_CONTRACT' => $cok_contract_def,
            ],
        ];
        if ($new_ID = $add->Add($arAdd)) {
            // сохраняем согласие
            if ($arData['user']['agreement'] == 1) {
                Consent::addByContext(6, $arAdd['NAME'], 'Запись на оформление сделки', []);
            }

            // отправляем почту
            $message_ids = ['83', '84'];
            $arDealFields = [
                'office_id' => $this->helper->forSql($arData['office']['id']),
                'services' => $this->helper->forSql($arData['services']),
                'USER_EMAIL' => $this->helper->forSql($arData['user']['email']),
                'USER_PHONE' => $this->helper->forSql($arData['user']['phone']),
                'USER_FIO' => $this->helper->forSql($arAdd['NAME']),
                'BANK_REGION' => $this->helper->forSql($arData['region']['regName']),
                'BANK_OFFICE' => $this->helper->forSql($arData['office']['name']),
                'BANK_DATE' => $this->helper->forSql($arData['date']),
                'BANK_TIME' => $this->helper->forSql($arData['time']),
            ];
            Bank::sendMail($arDealFields, $message_ids);

            // отправляем смс
            $smsFields = [
                'smsMessage' => 'smsbilain-mes-add-deal',
                'name' => $this->helper->forSql($arData['user']['name']),
                'office' => $this->helper->forSql($arData['office']['name']),
                'date' => $this->helper->forSql($arData['date']),
                'time' => $this->helper->forSql($arData['time']),
                'phone' => $this->helper->forSql($arData['user']['phone']),
            ];
            $sms_res = Bank::sendSMS($smsFields);

            return ['success' => 'Ok', 'regNewId' => $new_ID, 'sms' => $sms_res];
        } else {
            return ['error' => $add->LAST_ERROR];
        }
    }

    public function searchUserAction(string $rCard, string $phone)
    {
        $arOut = ['id' => '', 'lastname' => '', 'name' => '', 'surname' => '', 'phone' => '', 'email' => '', 'rCard' => ''];

        $filter = [];
        if (!empty($phone)) {
            $from = preg_replace('/[^0-9]/', '', $this->helper->forSql($phone));
            $to = '+' . sprintf("%s (%s) %s-%s-%s",
                    substr($from, 0, 1),
                    substr($from, 1, 3),
                    substr($from, 4, 3),
                    substr($from, 7, 2),
                    substr($from, 9)
                );
            $filter['=PERSONAL_MOBILE'] = $to;
        }
        if (!empty($rCard)) {
            $filter['=UF_CART_NUM'] = $rCard;
        }
        if (!empty($filter)) {
            $user = UserTable::getList([
                'filter' => $filter,
                'select' => ['ID', 'NAME', 'LAST_NAME', 'SECOND_NAME', 'EMAIL', 'PERSONAL_MOBILE', 'UF_CART_NUM'],
            ])->fetch();

            $arOut['id'] = $user['ID'];
            $arOut['name'] = $user['NAME'];
            $arOut['lastname'] = $user['LAST_NAME'];
            $arOut['surname'] = $user['SECOND_NAME'];
            $arOut['phone'] = preg_replace('/[^0-9]/', '', $user['PERSONAL_MOBILE']);
            $arOut['email'] = $user['EMAIL'];
            $arOut['rCard'] = $user['UF_CART_NUM'];
        }

        return $arOut;
    }

    public function getBookingListAction(array $arData)
    {
        global $USER;

        $arOut = [
            'date' => $this->helper->forSql($arData['date']),
            'officeId' => $this->helper->forSql($arData['officeId']),
            'regList' => []
        ];
        $usrID = $USER->GetID();

        if (!empty($arData['date']) && !empty($arData['officeId'])) {
            $filter = ['IBLOCK_ID' => $this->IBLOCK_ID_REESTR, 'ACTIVE' => 'Y', 'PROPERTY_BANK_DATE' => $arData['date'],
                'PROPERTY_BANK_OFFICE' => $arData['officeId']];
            $select = ['ID', 'IBLOCK_ID', 'PROPERTY_BANK_TIME'];
            $rs = CIBlockElement::GetList(['PROPERTY_BANK_TIME' => 'ASC'], $filter, false, false, $select);
            while ($ar = $rs->Fetch()) {
                $arOut['regList'][] = $ar['PROPERTY_BANK_TIME_VALUE'];
            }
        }

        $arRes = [];
        $arBook = [];
        $arBookNot = [];
        $bookFilter = ['IBLOCK_ID' => $this->IBLOCK_ID_REESTR, 'ACTIVE' => 'Y', 'PROPERTY_BANK_DATE' => $this->helper->forSql($arData['date']),
            'PROPERTY_BANK_STATUS' => 873];
        $bookFilter[] = [
            "LOGIC" => "OR",
            ['PROPERTY_BANK_PHONE' => $this->helper->forSql($arData['phone'])],
            ['PROPERTY_BANK_EMAIL' => $this->helper->forSql($arData['email'])],
        ];
        $bookSelect = ['ID', 'IBLOCK_ID', 'PROPERTY_BANK_DATE', 'PROPERTY_BANK_TIME', 'PROPERTY_BANK_OFFICE.NAME',
            'PROPERTY_BANK_SERVICES'];
        $rsBk = CIBlockElement::GetList([], $bookFilter, false, false, $bookSelect);
        while ($arBk = $rsBk->Fetch()) {
            $arBook[] = [
                'id' => $arBk['ID'],
                'date' => $arBk['PROPERTY_BANK_DATE_VALUE'],
                'time' => str_replace(':', '-', $arBk['PROPERTY_BANK_TIME_VALUE']),
                'office' => $arBk['PROPERTY_BANK_OFFICE_NAME'],
                'services' => json_decode($arBk['PROPERTY_BANK_SERVICES_VALUE'], 1),
            ];
            $arBookNot[] = ['id' => $arBk['ID']];
        }
        $arDiff = array_intersect([1, 5, 6, 8, 19], $USER->GetUserGroupArray());
        if ($arData['authId'] == $usrID && !empty($arDiff)) {
            $arRes['existDealsForBank'] = $arBook;
        } elseif ($arData['authId'] != $usrID) {
            $arRes['existDealsForUser'] = $arBookNot;
        }

        $arOut['doubleData'] = $arRes;

        return $arOut;
    }
}

