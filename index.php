<?php

use Bitrix\Highloadblock\HighloadBlockTable;
use Bitrix\Main\Application;
use Bitrix\Main\Config\Option;
use Bitrix\Main\EventManager;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\ModuleManager;

Loc::loadMessages(__FILE__);

class sotkom_realtors extends CModule
{
    var $highloadBlockName;
    var $highloadBlockTable;

    function __construct()
    {
        $arModuleVersion = array();
        include(__DIR__ . "/version.php");

        $this->highloadBlockName = 'RealtorCart';
        $this->highloadBlockTable = 'hl_realtor_cart';

        $this->MODULE_ID = 'sotkom.realtors';
        $this->MODULE_VERSION = $arModuleVersion["VERSION"];
        $this->MODULE_VERSION_DATE = $arModuleVersion["VERSION_DATE"];
        $this->MODULE_NAME = Loc::getMessage("SOTKOM_REALTORS_NAME");
        $this->MODULE_DESCRIPTION = '';

        $this->PARTNER_NAME = Loc::getMessage("SOTKOM_REALTORS_PARTNER_NAME");
        $this->PARTNER_URI = Loc::getMessage("SOTKOM_REALTORS_PARTNER_URI");

        $this->MODULE_SORT = 1;
        $this->SHOW_SUPER_ADMIN_GROUP_RIGHTS = 'Y';
        $this->MODULE_GROUP_RIGHTS = "Y";
    }

    function DoInstall()
    {
        global $APPLICATION;

        ModuleManager::registerModule($this->MODULE_ID);

        $this->InstallEvents();
        if ($hlblockID = $this->InstallHLBlock()) {
            Option::set($this->MODULE_ID, 'hlblockID', $hlblockID);
        }

        $APPLICATION->IncludeAdminFile(Loc::getMessage("SOTKOM_REALTORS_INSTALL_MODULE"), $this->GetPath() . "/install/step.php");
    }

    function InstallEvents()
    {
        EventManager::getInstance()->registerEventHandler('main', 'OnBeforeUserRegister', $this->MODULE_ID, 'Sotkom\Realtors\Event', 'OnBeforeUserRegisterHandler');
        EventManager::getInstance()->registerEventHandler('main', 'OnAfterUserRegister', $this->MODULE_ID,
            'Sotkom\Realtors\Event', 'OnAfterUserRegisterHandler');
        EventManager::getInstance()->registerEventHandler('main', 'OnUserDelete', $this->MODULE_ID,
            'Sotkom\Realtors\Event', 'OnUserDeleteHandler');
        EventManager::getInstance()->registerEventHandler('main', 'OnBeforeUserUpdate', $this->MODULE_ID,
            'Sotkom\Realtors\Event', 'OnBeforeUserUpdateHandler');
        EventManager::getInstance()->registerEventHandler('main', 'OnAfterUserUpdate', $this->MODULE_ID,
            'Sotkom\Realtors\Event', 'OnAfterUserUpdateHandler');
    }

    function InstallHLBlock()
    {
        self::IncludeModule('highloadblock');

        $filter = array(
            'select' => array('ID'),
            'filter' => array('=NAME' => $this->highloadBlockName)
        );
        $hlblock = HighloadBlockTable::getList($filter)->fetch();
        if (is_array($hlblock) && !empty($hlblock))
            return $hlblock['ID'];

        $hlBlockData = array(
            "NAME" => $this->highloadBlockName,
            "TABLE_NAME" => $this->highloadBlockTable
        );
        $result = HighloadBlockTable::add($hlBlockData);
        if ($hlblockID = $result->getId()) {
            $userTypeEntity = new CUserTypeEntity();
            $arrEntity = array('CART_NUM', 'USER_ID');
            foreach ($arrEntity as $entity) {
                $userTypeData = array(
                    "ENTITY_ID" => "HLBLOCK_" . $hlblockID,
                    "FIELD_NAME" => "UF_" . $entity,
                    "USER_TYPE_ID" => "string",
                    "XML_ID" => "XML_ID_" . $entity,
                    "SORT" => 100,
                    "MULTIPLE" => "N",
                    "MANDATORY" => "N",
                    "SHOW_FILTER" => "N",
                    "SHOW_IN_LIST" => "",
                    "EDIT_IN_LIST" => "",
                    "IS_SEARCHABLE" => "N",
                    "SETTINGS" => array(
                        "DEFAULT_VALUE" => "",
                        "SIZE" => "20",
                        "ROWS" => "1",
                        "MIN_LENGTH" => "0",
                        "MAX_LENGTH" => "0",
                        "REGEXP" => "",
                    ),
                    "EDIT_FORM_LABEL" => array(
                        "ru" => "",
                        "en" => "",
                    ),
                    "LIST_COLUMN_LABEL" => array(
                        "ru" => "",
                        "en" => "",
                    ),
                    "LIST_FILTER_LABEL" => array(
                        "ru" => "",
                        "en" => "",
                    ),
                    "ERROR_MESSAGE" => array(
                        "ru" => "",
                        "en" => "",
                    ),
                    "HELP_MESSAGE" => array(
                        "ru" => "",
                        "en" => "",
                    ),
                );
                $userTypeId = $userTypeEntity->Add($userTypeData);
            }
            return $hlblockID;
        }
        return false;
    }

    public function GetPath($notDocumentRoot = false)
    {
        if ($notDocumentRoot)
            return str_ireplace(Application::getDocumentRoot(), '', dirname(__DIR__));
        else
            return dirname(__DIR__);
    }

    function DoUninstall()
    {
        global $APPLICATION;
        $context = Application::getInstance()->getContext();
        $request = $context->getRequest();

        if ($request['step'] < 2) {
            $APPLICATION->IncludeAdminFile(Loc::getMessage("SOTKOM_REALTORS_UNINSTALL_MODULE"), $this->GetPath() . "/install/unstep1.php");
        } elseif ($request['step'] == 2) {
            $this->UninstallEvents();
            if ($request['savehlblock'] != 'Y') {
                $this->UninistallHLBlock(Option::get($this->MODULE_ID, 'hlblockID'));
                Option::delete($this->MODULE_ID);
            }
            ModuleManager::unRegisterModule($this->MODULE_ID);
            $APPLICATION->IncludeAdminFile(Loc::getMessage("SOTKOM_REALTORS_UNINSTALL_MODULE"), $this->GetPath() . "/install/unstep2.php");
        }
    }

    function UninstallEvents()
    {
        EventManager::getInstance()->unRegisterEventHandler('main', 'OnBeforeUserRegister', $this->MODULE_ID, 'Sotkom\Realtors\Event', 'OnBeforeUserRegisterHandler');
        EventManager::getInstance()->unRegisterEventHandler('main', 'OnAfterUserRegister', $this->MODULE_ID,
            'Sotkom\Realtors\Event', 'OnAfterUserRegisterHandler');
        EventManager::getInstance()->unRegisterEventHandler('main', 'OnUserDelete', $this->MODULE_ID,
            'Sotkom\Realtors\Event', 'OnUserDeleteHandler');
        EventManager::getInstance()->unRegisterEventHandler('main', 'OnBeforeUserUpdate', $this->MODULE_ID,
            'Sotkom\Realtors\Event', 'OnBeforeUserUpdateHandler');
        EventManager::getInstance()->unRegisterEventHandler('main', 'OnAfterUserUpdate', $this->MODULE_ID,
            'Sotkom\Realtors\Event', 'OnAfterUserUpdateHandler');
    }

    function UninistallHLBlock($hlblockID)
    {
        if ($hlblockID > 0) {
            self::IncludeModule('highloadblock');
            HighloadBlockTable::delete($hlblockID);
        }
    }
}
