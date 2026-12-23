<?php

namespace Sotkom\Realtors;

use Bitrix\Highloadblock\HighloadBlockTable;
use Bitrix\Main\Config\Option;
use Bitrix\Main\Diag\Debug;
use Bitrix\Main\Loader;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\SystemException;
use Bitrix\Main\UserConsent\Consent;
use CEvent;
use CUser;
use Gorobmen\Payment\Services\Bitrix24;

class event
{
    public static function OnBeforeUserRegisterHandler(&$arFields)
    {
        Debug::writeToFile('BeforeUserReg', 'EventRealtor', '/local/logs/show_events.log');
        Loader::includeModule('highloadblock');
        $hlblock = HighloadBlockTable::getById(Option::get('sotkom.realtors', 'hlblockID'))->fetch();
        $entity = HighloadBlockTable::compileEntity($hlblock);
        $entity_data_class = $entity->getDataClass();
        // проверяем номер карты на существование и занятость
        $arData = $entity_data_class::getList(array(
            'select' => array('*'),
            'order' => array(),
            'filter' => array('UF_CART_NUM' => $arFields['UF_CART_NUM'])
        ))->fetch();
        if (empty($arData)) {
            $GLOBALS['APPLICATION']->ThrowException(Loc::getMessage("SOTKOM_REALTORS_NOT_CARTNUM"));
            return false;
        }
        if (!empty($arData) && !empty($arData['UF_USER_ID'])) {
            $GLOBALS['APPLICATION']->ThrowException(Loc::getMessage("SOTKOM_REALTORS_USED_CARTNUM"));
            return false;
        }
        // проверяем email на занятось
        $by = "ID";
        $order = 'desc';
        $arUserEmail = CUser::GetList($by, $order, array('EMAIL' => $arFields['EMAIL']))->fetch();
        if (!empty($arUserEmail)) {
            $GLOBALS['APPLICATION']->ThrowException(Loc::getMessage("SOTKOM_REALTORS_USED_EMAIL"));
            return false;
        }
        // добавляем email в свойство истории изменений
        $arFields['UF_HISTORY_EMAIL'] = $arFields['EMAIL'];
        // проверяем телефон на занятость
        $arUserPhone = CUser::GetList($by, $order, array('PERSONAL_MOBILE' => $arFields['PERSONAL_MOBILE']))->fetch();
        if (!empty($arUserPhone)) {
            $GLOBALS['APPLICATION']->ThrowException(str_replace('#PHONE#', $arUserPhone['PERSONAL_MOBILE'],
                Loc::getMessage("SOTKOM_REALTORS_USED_PHONE")));
            return false;
        }
        // добавляем телефон в свойство истории изменений
        $arFields['UF_HISTORY_PHONE'] = $arFields['PERSONAL_MOBILE'];
    }

    public static function OnAfterUserRegisterHandler(&$arFields)
    {
        Debug::writeToFile('AfterUserReg', 'EventRealtor', '/local/logs/show_events.log');
        if ($arFields["USER_ID"] > 0) {
            Loader::includeModule('highloadblock');
            $hlblock = HighloadBlockTable::getById(Option::get('sotkom.realtors', 'hlblockID'))->fetch();
            $entity = HighloadBlockTable::compileEntity($hlblock);
            $entity_data_class = $entity->getDataClass();

            $dataID = $entity_data_class::getList(array(
                "select" => array("ID"),
                "order" => array(),
                "filter" => array("UF_CART_NUM" => $arFields['UF_CART_NUM'])
            ))->fetch()['ID'];

            $dataUpd = array(
                'UF_USER_ID' => $arFields["USER_ID"],
            );
            $result = $entity_data_class::update($dataID, $dataUpd);

            Consent::addByContext(
                $arFields['UF_CONSENT_ID'],
                $arFields["LAST_NAME"] . ' ' . $arFields['NAME'] . ' ' . $arFields['SECOND_NAME'],
                'Регистрация',
                array(
                    'USER_ID' => $arFields["USER_ID"]
                )
            );
        }
    }

    public static function OnUserDeleteHandler($user_id)
    {
        Debug::writeToFile('UserDel', 'EventRealtor', '/local/logs/show_events.log');
        if ($user_id > 0) {
            Loader::includeModule('highloadblock');
            $hlblock = HighloadBlockTable::getById(Option::get('sotkom.realtors', 'hlblockID'))->fetch();
            $entity = HighloadBlockTable::compileEntity($hlblock);
            $entity_data_class = $entity->getDataClass();

            $dataID = $entity_data_class::getList(array(
                "select" => array("ID"),
                "order" => array(),
                "filter" => array("UF_USER_ID" => $user_id)
            ))->fetch()['ID'];

            if (!empty($dataID)) {
                $result = $entity_data_class::Delete($dataID);
            }
        }
    }

    public static function OnBeforeUserUpdateHandler(&$arFields)
    {
        // отправляем почту о активации пользователя при смене пароля, и добавляем контакт в CRM
        if (!empty($arFields['PASSWORD'])) {
            Debug::writeToFile('BeforeUserUpdate_PASSWORD', 'EventRealtor', '/local/logs/show_events.log');

            $arUserOld = CUser::GetList($by = "ID", $order = 'desc', array('ID' => $arFields['ID']))->fetch();
            if ($arUserOld['ACTIVE'] == 'N' && $arFields['ACTIVE'] == 'Y') {
                Loader::includeModule('highloadblock');
                $hlblock = HighloadBlockTable::getById(Option::get('sotkom.realtors', 'realtors-office'))->fetch();
                $entity = HighloadBlockTable::compileEntity($hlblock);
                $entity_data_class = $entity->getDataClass();

                $dataOffice = $entity_data_class::getList(array(
                    "select" => array("*"),
                    "order" => array(),
                    "filter" => array("ID" => $arFields['UF_OFFICES'])
                ))->fetch();

                $arEventBankFields = [
                    'EMAIL' => $arUserOld['EMAIL'],
                    'REALTOR_IO' => $arUserOld['NAME'] . ' ' . $arUserOld['SECOND_NAME'],
                    'REALTOR_NUMCART' => $arUserOld['UF_CART_NUM'],
                    'REALTOR_LAST_NAME' => $arUserOld['LAST_NAME'],
                    'REALTOR_NAME' => $arUserOld['NAME'],
                    'REALTOR_SECOND_NAME' => $arUserOld['SECOND_NAME'],
                    'REALTOR_BIRTHDAY' => $arUserOld['PERSONAL_BIRTHDAY'],
                    'REALTOR_PHONE' => $arUserOld['PERSONAL_MOBILE'],
                    'BANK_OFFICE' => $dataOffice['UF_OFFICE_NAME'],
                    'BANK_FIO' => $dataOffice['UF_OFFICE_FIO'],
                    'BANK_PHONE' => $dataOffice['UF_OFFICE_PHONE'],
                    'BANK_ADDRESS' => $dataOffice['UF_OFFICE_ADDRESS'],
                    'BANK_EMAIL' => $dataOffice['UF_OFFCE_EMAIL']
                ];
                $event = new CEvent;
                $event->Send("NEW_REALTORS", 's1', $arEventBankFields);

                // добавляем пользователя в контакты CRM
                if (!Loader::includeModule('gorobmen.payment')) {
                    throw new SystemException('Модуль gorobmen.payment не найден');
                }
                $hook = new Bitrix24($arFields['ID']);
                if (!empty($hook->isActive)) $hook->stepKR();
            }
        }

        if (!empty($arFields['PERSONAL_MOBILE']) && !empty($arFields['EMAIL'])) {
            Debug::writeToFile('BeforeUserUpdate_MOBILE_EMAIL', 'EventRealtor', '/local/logs/show_events.log');

            $by = "ID";
            $order = 'desc';
            // проверяем телефон на занятость
            $arUserPhone = CUser::GetList($by, $order, array('PERSONAL_MOBILE' => $arFields['PERSONAL_MOBILE'],
                '!ID' => $arFields['ID']))
                ->fetch();
            if (!empty($arUserPhone)) {
                $GLOBALS['APPLICATION']->ThrowException(str_replace('#PHONE#', $arUserPhone['PERSONAL_MOBILE'], Loc
                    ::getMessage("SOTKOM_REALTORS_USED_PHONE")));
                return false;
            } else {
                $arUser = CUser::GetList($by, $order, array('ID' => $arFields['ID']), array("SELECT" => array("UF_*")))->fetch();
                // проверяем изменяется ли телефон
                if ($arUser['PERSONAL_MOBILE'] != $arFields['PERSONAL_MOBILE']) {
                    $arFields['LOGIN'] = $arFields['PERSONAL_MOBILE'];
                    $arFields['PHONE_NUMBER'] = preg_replace("/[^+0-9]/", '', $arFields['PERSONAL_MOBILE']);
                    $arFields['UF_HISTORY_PHONE'] = $arUser['UF_HISTORY_PHONE'] . ',' . $arFields['PERSONAL_MOBILE'];
                }
//			$GLOBALS['APPLICATION'] -> ThrowException('<pre>'.print_r($arUser,1).'</pre>');
//			return false;
            }
            // проверяем email на занятость
            $arUserEmail = CUser::GetList($by, $order, array('EMAIL' => $arFields['EMAIL'],
                '!ID' => $arFields['ID']))
                ->fetch();
            if (!empty($arUserEmail)) {
//				$GLOBALS['APPLICATION'] -> ThrowException(Loc ::getMessage("SOTKOM_REALTORS_USED_EMAIL"));
//				return false;
            } else {
                $arUser = CUser::GetList($by, $order, array('ID' => $arFields['ID']), array("SELECT" => array("UF_*")))->fetch();
                // проверяем изменяется ли email
                if ($arUser['EMAIL'] != $arFields['EMAIL']) {
                    $arFields['UF_HISTORY_EMAIL'] = $arUser['UF_HISTORY_EMAIL'] . ',' . $arFields['EMAIL'];
                }
            }
        }
    }

    public static function OnAfterUserUpdateHandler(&$arFields)
    {
        Debug::writeToFile('AfterUserUpdate', 'EventRealtor', '/local/logs/show_events.log');
    }
}
