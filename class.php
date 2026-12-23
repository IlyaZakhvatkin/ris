<?php

namespace Sotkom\Realtors\Services;

use Bitrix\Highloadblock\HighloadBlockTable;
use Bitrix\Main\Config\Option;
use Bitrix\Main\Loader;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\SystemException;
use Bitrix\Main\UserConsent\Consent;
use CEvent;
use CUser;
use Gorobmen\Payment\Services\Bitrix24;

Loc::loadMessages(__FILE__);

class RealtorsEvents
{
    /** Проверяем существуеь ли пользователь с таким email или телефоном */
    static public function checkBeforeCardRegister(array &$arFields): void
    {
        $entity_data_class = self::getHlDataClass('hlblockID');

        // проверяем номер карты на существование и занятость
        $arData = $entity_data_class::getList([
            'select' => ['*'],
            'order' => [],
            'filter' => ['UF_CART_NUM' => $arFields['UF_CART_NUM']],
        ])->fetch();

        if (empty($arData)) {
            throw new SystemException(Loc::getMessage("SOTKOM_REALTORS_NOT_CARTNUM"));
        }

        if (!empty($arData) && !empty($arData['UF_USER_ID'])) {
            throw new SystemException(Loc::getMessage("SOTKOM_REALTORS_USED_CARTNUM"));
        }

        // проверяем email на занятость
        $by = "ID";
        $order = 'desc';
        $arUserEmail = CUser::GetList($by, $order, ['EMAIL' => $arFields['EMAIL']])->fetch();
        if (!empty($arUserEmail)) {
            throw new SystemException(Loc::getMessage("SOTKOM_REALTORS_USED_EMAIL"));
        }

        // добавляем email в свойство истории изменений
        $arFields['UF_HISTORY_EMAIL'] = $arFields['EMAIL'];

        // проверяем телефон на занятость
        $arUserPhone = CUser::GetList($by, $order, ['PERSONAL_MOBILE' => $arFields['PERSONAL_MOBILE']])->fetch();
        if (!empty($arUserPhone)) {
            throw new SystemException(
                str_replace('#PHONE#', $arUserPhone['PERSONAL_MOBILE'], Loc::getMessage("SOTKOM_REALTORS_USED_PHONE"))
            );
        }

        // добавляем телефон в свойство истории изменений
        $arFields['UF_HISTORY_PHONE'] = $arFields['PERSONAL_MOBILE'];
    }

    /** Сохраняем согласие на обработку персональных данных */
    static public function approveContract(array $userFields): void
    {
        if ((int)$userFields['USER_ID'] <= 0) return;

        $entity_data_class = self::getHlDataClass('hlblockID');

        $row = $entity_data_class::getList([
            'select' => ['ID'],
            'filter' => ['UF_CART_NUM' => $userFields['UF_CART_NUM']],
        ])->fetch();

        if (!empty($row['ID'])) {
            $entity_data_class::update($row['ID'], [
                'UF_USER_ID' => $userFields['USER_ID'],
            ]);
        }

        if (!empty($userFields['UF_CONSENT_ID'])) {
            $fullName = trim(implode(' ', [
                $userFields['LAST_NAME'] ?? '',
                $userFields['NAME'] ?? '',
                $userFields['SECOND_NAME'] ?? '',
            ]));

            Consent::addByContext(
                (int)$userFields['UF_CONSENT_ID'],
                $fullName,
                'Регистрация',
                ['USER_ID' => (int)$userFields['USER_ID']]
            );
        }
    }

    /** При активации карты отправляет сообщение админу и риэлторк, а так же создание записи в Битрикс24 */
    static public function afterCardRegister(array $arFields): void
    {
        $by = 'ID';
        $order = 'desc';
        $arUserOld = CUser::GetList($by, $order, ['ID' => $arFields['ID']])->fetch();

        // После подключения проверить правильно ли сработает условие!!!
        if ($arUserOld['ACTIVE'] === 'N' && $arFields['ACTIVE'] === 'Y') {
            $entity_data_class = self::getHlDataClass('realtors-office');
            $dataOffice = $entity_data_class::getList([
                'select' => ['*'],
                'filter' => ['ID' => $arFields['UF_OFFICES']],
            ])->fetch();

            $arEventBankFields = [
                'EMAIL' => $arUserOld['EMAIL'],
                'REALTOR_IO' => $arUserOld['NAME'] . ' ' . $arUserOld['SECOND_NAME'],
                'REALTOR_NUMCART' => $arUserOld['UF_CART_NUM'],
                'REALTOR_LAST_NAME' => $arUserOld['LAST_NAME'],
                'REALTOR_NAME' => $arUserOld['NAME'],
                'REALTOR_SECOND_NAME' => $arUserOld['SECOND_NAME'],
                'REALTOR_BIRTHDAY' => $arUserOld['PERSONAL_BIRTHDAY'],
                'REALTOR_PHONE' => $arUserOld['PERSONAL_MOBILE'],
                'BANK_OFFICE' => $dataOffice['UF_OFFICE_NAME'] ?? '',
                'BANK_FIO' => $dataOffice['UF_OFFICE_FIO'] ?? '',
                'BANK_PHONE' => $dataOffice['UF_OFFICE_PHONE'] ?? '',
                'BANK_ADDRESS' => $dataOffice['UF_OFFICE_ADDRESS'] ?? '',
                'BANK_EMAIL' => $dataOffice['UF_OFFCE_EMAIL'] ?? '',
            ];

            $event = new CEvent();
            $event->Send('NEW_REALTORS', 's1', $arEventBankFields);

            // добавляем пользователя в контакты CRM - Потом проверить по логике процесса нужно ли тут это!!!
            if (!Loader::includeModule('gorobmen.payment')) {
                throw new SystemException('Модуль gorobmen.payment не найден');
            }

            $hook = new Bitrix24($arFields['ID']);
            if (!empty($hook->isActive)) $hook->stepKR();
        }        
    }

    /** При обновлении пользователя проверяет уникальность нового телефона и email */
    static public function afterUserUpdate(array &$arFields): void
    {
        $by = 'ID';
        $order = 'desc';
        // получаем текущие данные пользователя один раз для проверки изменений телефона и email
        $arUser = CUser::GetList(
            $by,
            $order,
            ['ID' => $arFields['ID']],
            ['SELECT' => ['UF_*']]
        )->fetch();

        if (!$arUser) return;

        // проверяем и обновляем телефон
        if (!empty($arFields['PERSONAL_MOBILE'])) {
            $arUserPhone = CUser::GetList($by, $order, [
                'PERSONAL_MOBILE' => $arFields['PERSONAL_MOBILE'],
                '!ID' => $arFields['ID'],
            ])->fetch();

            if (!empty($arUserPhone)) {
                throw new SystemException(
                    str_replace('#PHONE#', $arUserPhone['PERSONAL_MOBILE'], Loc::getMessage('SOTKOM_REALTORS_USED_PHONE'))
                );
            }

            if ($arUser['PERSONAL_MOBILE'] !== $arFields['PERSONAL_MOBILE']) {
                $arFields['LOGIN'] = $arFields['PERSONAL_MOBILE'];
                $arFields['PHONE_NUMBER'] = preg_replace('/[^+0-9]/', '', $arFields['PERSONAL_MOBILE']);
                $arFields['UF_HISTORY_PHONE'] = implode(',', array_filter([
                    $arUser['UF_HISTORY_PHONE'] ?? '',
                    $arFields['PERSONAL_MOBILE'],
                ]));
            }
        }

        // проверяем и обновляем email
        if (!empty($arFields['EMAIL'])) {
            $arUserEmail = CUser::GetList($by, $order, [
                'EMAIL' => $arFields['EMAIL'],
                '!ID' => $arFields['ID'],
            ])->fetch();

            if (empty($arUserEmail) && $arUser['EMAIL'] !== $arFields['EMAIL']) {
                $arFields['UF_HISTORY_EMAIL'] = implode(',', array_filter([
                    $arUser['UF_HISTORY_EMAIL'] ?? '',
                    $arFields['EMAIL'],
                ]));
            }
        }
    }

    /** При удалении пользователя мы удаляем запись её номер - может оставить в событиях!!! */
    static public function onUserDelete(int $userId): void
    {
        if ($userId <= 0) return;

        $entity_data_class = self::getHlDataClass('hlblockID');

        $row = $entity_data_class::getList([
            'select' => ['ID'],
            'filter' => ['UF_USER_ID' => $userId],
        ])->fetch();

        if (!empty($row['ID'])) {
            $entity_data_class::delete($row['ID']);
        }
    }

    static private function getHlDataClass(string $optionName): string
    {
        if (!Loader::includeModule('highloadblock')) {
            throw new SystemException('Модуль highloadblock не установлен');
        }

        $hlBlockId = (int)Option::get('sotkom.realtors', $optionName);
        if ($hlBlockId <= 0) {
            throw new SystemException("Не задан ID highload-блока в настройке '{$optionName}'");
        }

        $hlblock = HighloadBlockTable::getById($hlBlockId)->fetch();
        if (empty($hlblock)) {
            throw new SystemException("Highload-блок с ID {$hlBlockId} не найден");
        }

        $entity = HighloadBlockTable::compileEntity($hlblock);

        return $entity->getDataClass();
    }
}
