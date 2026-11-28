<?php if (!defined("B_PROLOG_INCLUDED") || B_PROLOG_INCLUDED !== true) die();

use Bitrix\Iblock\Elements\ElementBiznesTable;
use Bitrix\Main\Engine\Contract\Controllerable;
use Bitrix\Main\Engine\ActionFilter;
use Bitrix\Main\Loader;
use Bitrix\Main\UserTable;
use Gorobmen\Balance\Services\StatisticsData;

class vueStatistics extends CBitrixComponent implements Controllerable
{
    public function __construct($component = null)
    {
        parent::__construct($component);

        Loader::includeModule('iblock');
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

    public function executeComponent()
    {
        $this->getResult();
        $this->includeComponentTemplate();
    }

    protected function getResult()
    {
        global $USER;

        $usrID = (int)$USER->GetID();
        $role = $this->getRole();

        $this->arResult['authUser'] = ['id' => $usrID, 'role' => $role];

        $arRealtors = [];

        if (in_array($role, ['listAdmin', 'rsbGrope', 'listManager', 'listSecretary'])) {
            $usr_group_id = ($role == 'rsbGrope') ? $usrID : 0;
            $arRealtors = $this->getBizRealtors($usr_group_id);
        }

        $this->arResult['realtors'] = $arRealtors;
    }

    /** Запрос от vue statistics для получения данных по статистике или ссылку на excel файл на скачивание */
    public function getStatisticsDataAction($arData = [])
    {
        global $USER;
        if (!empty($arData['type'])) {
            $arData['arFilter'] = [
                'dateStart' => !empty($arData['start']) ? date('d.m.Y', strtotime($arData['start'])) : '',
                'dateEnd'   => !empty($arData['end']) ? date('d.m.Y', strtotime($arData['end'])) : '',
                'OBJ_ID'    => $arData['objId'] ?? '',
            ];
            if (!empty($arData['realtorId'])) {
                $role = $this->getRole($arData['realtorId']);
                if ($role == 'rsbGrope') {
                    $arData['arFilter']['OBJ_RSB'] = $arData['realtorId'];
                } else {
                    $arData['arFilter']['OBJ_RIELTOR'] = $arData['realtorId'];
                }
            } else {
                $role = $this->getRole();
                if ($role == 'rsbGrope') {
                    $arData['arFilter']['OBJ_RSB'] = $USER->GetID();
                }
                if ($role == 'realtor' || $role == 'rsbSingle') {
                    $arData['arFilter']['OBJ_RIELTOR'] = $USER->GetID();
                }
            }
            if ($arData['type'] == 'file') {
                $arData['outExcel'] = 'Y';
                if ($excel = $this->getExcel($arData)) {
                    if (!empty($excel['error'])) {
                        return ['status' => 'error', 'type' => $arData['type'], 'message' => $excel['error']];
                    }
                    if (!empty($excel['warning'])) {
                        return ['status' => 'ok', 'type' => $arData['type'], 'message' => $excel['warning']];
                    }
                    if (!empty($excel['link'])) {
                        return ['status' => 'ok', 'type' => $arData['type'], 'file' => $excel['link']];
                    }
                } else {
                    return ['status' => 'error', 'message' => 'Ошибка при создании выгрузки в Excel'];
                }
            }
            if ($arData['type'] == 'chart') {
                $arData['outChart'] = 'Y';
                $chart = $this->getDataChart($arData);
                if ($chart !== false) {
                    return ['status' => 'ok', 'type' => $arData['type'], 'chart' => $chart];
                } else {
                    return ['status' => 'error', 'message' => 'Ошибка при выгрузке данных для диаграммы'];
                }
            }
        }

        return [];
    }

    private function getExcel(array $arData = [])
    {
        if (!Loader::includeModule('gorobmen.balance')) {
            return ['error' => 'Module gorobmen.balance not found'];
        }

        try {
            $service = new StatisticsData();
            $result = $service->getExcel($arData);

            if (!empty($result['warning'])) {
                return ['warning' => $result['warning']];
            }

            if (!empty($result['link'])) {
                return [
                    'link'        => $result['link'],
                    'dateWarning' => $result['dateWarning'] ?? false,
                ];
            }
        } catch (\Throwable $e) {
            return ['error' => $e->getMessage()];
        }

        return false;
    }

    private function getDataChart(array $arData = [])
    {
        if (!Loader::includeModule('gorobmen.balance')) {
            return false;
        }

        try {
            $service = new StatisticsData();
            return $service->getDataChart($arData);
        } catch (\Throwable $e) {
            return false;
        }
    }

    /** Определяем роль текущего пользователя */
    private function getRole($id = 0)
    {
        global $USER;

        $role = 'realtor';
        $arUsrGroup = ($id > 0) ? CUSER::GetUserGroup($id) : $USER->GetUserGroupArray();

        // администратор
        if (in_array('1', $arUsrGroup))
            $role = 'listAdmin';
        // руководитель
        if (in_array('17', $arUsrGroup))
            $role = 'listManager';
        // Офис менеджер
        if (in_array('13', $arUsrGroup))
            $role = 'listSecretary';
        // РСБ Группа
        if (in_array('10', $arUsrGroup))
            $role = 'rsbGrope';
        // РСБ Персональный
        if (in_array('12', $arUsrGroup) && !in_array('10', $arUsrGroup))
            $role = 'rsbSingle';

        return $role;
    }

    /** Получаем риэлторов из бизнес-единиц */
    private function getBizRealtors($usr_group_id = 0)
    {
        $arOut = [];
        $arBizUsers = [];
        $allRealtorID = [];
        $rs = ElementBiznesTable::getList([
            'select' => ['ID', 'IBLOCK_SECTION_ID', 'REALTOR_' => 'BIZ_REALTOR', 'MANAGER_' => 'BIZ_MANAGER'],
            'filter' => ['ACTIVE' => 'Y'],
        ]);
        while ($ar = $rs->fetch()) {
            $allRealtorID[] = $ar['REALTOR_VALUE'];
            $arBizUsers[$ar['IBLOCK_SECTION_ID']][] = $ar;
        }

        $arGroupRealtor = [];
        foreach ($arBizUsers as $k => $biz) {
            if (count($biz) > 1) {
                $tmp = [];
                $gr_key = false;
                foreach ($biz as $bz) {
                    $tmp[] = $bz['REALTOR_VALUE'];
                    if (!empty($bz['MANAGER_VALUE']))
                        $gr_key = $bz['REALTOR_VALUE'];
                }
                if ($gr_key)
                    $arGroupRealtor[$gr_key] = $tmp;
            }
        }

        if ($usr_group_id > 0) {
            $allRealtorID = $arGroupRealtor[$usr_group_id] ?? [];
        }
        if (empty($allRealtorID)) {
            return [];
        }

        $usrIdToFio = [];
        $rsUs = UserTable::getList([
            'filter' => ['ID' => $allRealtorID],
            'select' => ['ID', 'NAME', 'LAST_NAME', 'SECOND_NAME'],
        ]);
        while ($arUs = $rsUs->fetch()) {
            $usrIdToFio[$arUs['ID']] = mb_convert_case($arUs['LAST_NAME'] . ' ' . $arUs['NAME'] . ' ' . $arUs['SECOND_NAME'], MB_CASE_TITLE);
        }
        asort($usrIdToFio, SORT_STRING);

        foreach ($usrIdToFio as $id => $fio) {
            $arOut[] = ['value' => (int)$id, 'label' => $fio];
        }

        return $arOut;
    }

}
