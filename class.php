<?php /** Класс интеграция регистрации Карты риэлтора с Битрикс24 Контакты */

// Было local/php_interface/include/skaWebHookCart.php

namespace Gorobmen\Payment\Services;

use Bitrix\Highloadblock\HighloadBlockTable as HLBT;
use Bitrix\Main\LoaderException;
use CUser;
use CUserFieldEnum;

class Bitrix24
{
    /** ID пользователя РИС*/
    protected $uid = 0;
    /** статусы из справочника */
    public $arStatus = [];
    /** этапы создания/редактирования Компаний/контактов */
    protected $step = [
        'KR' => [
            'EXPORT' => 'Y',
            'OPENED' => 'Y',
            'HAS_PHONE' => 'Y',
            'HAS_EMAIL' => 'Y',
            'ASSIGNED_BY_ID' => 1, // ответственный (Поздняков Ю.)
        ],
        'PARTNER' => [], // создание бизнес-единицы
    ];
    /** коды пользовательских полей CRM */
    protected $ufields = [
        'cartNum' => 'UF_CRM_1629118174',
        'gmail' => 'UF_CRM_1631661166',
        'UF_OFFICES' => 'UF_CRM_1631829521'
    ];
    /** данные пользователя РИС */
    public $arUsr = [];
    /** ссылка Вебхука */
    public $outhURL = 'https://risrf.bitrix24.ru/rest/1/bul9ednweme2a0v6/';
    /** телефон пользователя РИС в формате +70000000000 */
    protected $phone = '';
    /** ID тип контакта */
    protected $type_id = 0;
    /** ID источника */
    protected $source_id = 0;
    /** тип телефона */
    protected $type_phone = 'MAILING';
    protected $type_phone_dop = 'MOBILE';
    /** тип email */
    protected $type_email = 'MAILING';
    protected $type_email_dop = 'WORK';
    /** ID статусов */
    protected $statusID = [
        'kr' => 41, // КР
        'regcart' => 221, // Регистрация карты
        'partner' => 49, // Партнер
        'realtuslugi' => 75, // Риэлторские услуги
        'oldRSB' => 171, // Бывший РСБ
        'oldRealt' => 227, // Бывший Сотрудник РСБ
        'personRSB' => 37, // РСБ - персональный
        'groupRSB' => 223, // РСБ - групповой
        'sotrudRSB' => 39, // Сотрудник у РСБ
        'stajerRSB' => 225, // Стажер у РСБ
        'oldPartner' => 43, // Бывший партнер
        'kandidat' => 313, // Кандидат
        'kandidatOtkaz' => 315, // Кандидат Отказ
        'rastorjenie' => 317 // Расторжение
    ];

    public function __construct($usrID = 0, $stp = '')
    {
        if ($usrID > 0) {
            $this->uid = $usrID;
            $filter = ["ID" => $usrID];
            $params = [
                'FIELDS' => ['ID', 'LOGIN', 'NAME', 'LAST_NAME', 'SECOND_NAME', 'EMAIL', 'PERSONAL_MOBILE', 'PERSONAL_BIRTHDAY'],
                'SELECT' => ['UF_CART_NUM', 'UF_USER_STATUS', 'UF_KANDIDAT_STATUS', 'UF_EMAIL_CORP', 'UF_EMAIL_GMAIL', 'UF_PHONE_DOP', 'UF_OFFICES']
            ];
            $this->arUsr = CUser::GetList($by = "ID", $order = "asc", $filter, $params)->Fetch();
            if (!empty($this->arUsr['LOGIN'])) {
                $this->phone = str_replace([" ", "(", ")", "-"], [""], $this->arUsr['LOGIN']);
            }
            if (!empty($this->arUsr['UF_USER_STATUS'])) {
                $this->arUsr['UF_USER_STATUS'] = CUserFieldEnum::GetList([], ['ID' => $this->arUsr['UF_USER_STATUS']])
                    ->Fetch()['XML_ID'];
            }
            if (empty($this->arUsr['UF_USER_STATUS']) && !empty($this->arUsr['UF_KANDIDAT_STATUS'])) {
                $this->arUsr['UF_USER_STATUS'] = CUserFieldEnum::GetList([], ['ID' => $this->arUsr['UF_KANDIDAT_STATUS']])
                    ->Fetch()['XML_ID'];
            }
            if (!empty($this->arUsr['UF_OFFICES'])) {
                $HlBlockId = 14; // hl-блок места выдачи карт риэлторов
                $hlblock = HLBT::getById($HlBlockId)->fetch();
                $entity = HLBT::compileEntity($hlblock);
                $entity_data_class = $entity->getDataClass();
                $this->arUsr['UF_OFFICES'] = $entity_data_class::getList(array(
                    'select' => array('ID', 'UF_OFFICE_ADDRESS'),
                    'filter' => array('ID' => $this->arUsr['UF_OFFICES'])
                ))->fetch()['UF_OFFICE_ADDRESS'];
            }
        }
        // получаем статусы из справочника
        $this->statusList();
        if (!empty($this->arStatus)) {
            $key_type = array_search($this->statusID['kr'], array_column($this->arStatus, 'ID'));
            $key_source = array_search($this->statusID['regcart'], array_column($this->arStatus, 'ID'));
            $key_comp_type = array_search($this->statusID['partner'], array_column($this->arStatus, 'ID'));
            $key_comp_sfera = array_search($this->statusID['realtuslugi'], array_column($this->arStatus, 'ID'));

            $this->step['KR']['TYPE_ID'] = $this->arStatus[$key_type]['STATUS_ID']; // тип контакта
            $this->step['KR']['SOURCE_ID'] = $this->arStatus[$key_source]['STATUS_ID']; // источник
            $this->step['PARTNER']['COMPANY_TYPE'] = $this->arStatus[$key_comp_type]['STATUS_ID']; // тип компании
            $this->step['PARTNER']['INDUSTRY'] = $this->arStatus[$key_comp_sfera]['STATUS_ID']; // сфера деятельности компании

        }
    }

    public function statusList($entity = ''): array
    {
        $action = 'crm.status.list';
        $queryData = [];
        if (!empty($entity)) {
            $queryData['filter'] = ["ENTITY_ID" => $entity];
        }
        $res = $this->executeHook($action, $queryData);
        $this->arStatus = $res['result'];

        return $this->arStatus;
    }

    public function contactCheck()
    {
        $action = 'crm.contact.list';
        $contactCheck = [];
        $msg = '';
        $queryData = [
            'select' => ["ID", "NAME", "LAST_NAME", "SECOND_NAME", "EMAIL", "PHONE", "TYPE_ID", "SOURCE_ID", "UF_CART_NUM"]
        ];

        // ищем по телефону
        if (!empty($this->phone)) {
            $queryData['filter'] = ['PHONE' => $this->phone];
            $contactCheck = $this->executeHook($action, $queryData);
            if ($contactCheck['total'] > 0)
                $msg = "Контакт с телефоном {$this->arUsr['LOGIN']} существует";
        }
        // ищем по email
        if ($contactCheck['total'] == 0 || empty($this->phone)) {
            $queryData['filter'] = ['EMAIL' => $this->arUsr['EMAIL']];
            $contactCheck = $this->executeHook($action, $queryData);
            if ($contactCheck['total'] > 0)
                $msg = "Контакт с email {$this->arUsr['EMAIL']} существует";
        }

        $contactCheck['res'] = ($contactCheck['total'] > 0) ? $msg : false;

        return $contactCheck;
    }

    public function contactCheckCart()
    {
        $action = 'crm.contact.list';
        $contactCheck = [];
        $msg = '';
        $queryData = [
            'select' => ["ID", "NAME", "LAST_NAME", "SECOND_NAME", "EMAIL", "PHONE", "COMPANY_ID", "TYPE_ID", "SOURCE_ID",
                $this->ufields['cartNum']]
        ];

        // ищем по номеру карты
        if (!empty($this->arUsr['UF_CART_NUM'])) {
            $queryData['filter'] = [$this->ufields['cartNum'] => $this->arUsr['UF_CART_NUM']];
        }

        $contactCheck = $this->executeHook($action, $queryData);

        return $contactCheck;
    }

    /** Добавление контакта в CRM */
    public function contactAdd(): array
    {
        $action = 'crm.contact.add';
        $queryData = [
            "fields" => $this->step['KR'],
            'params' => ["REGISTER_SONET_EVENT" => "Y"]
        ];
        $queryData['fields']["NAME"] = $this->arUsr['NAME'];
        $queryData['fields']["LAST_NAME"] = $this->arUsr['LAST_NAME'];
        $queryData['fields']["SECOND_NAME"] = $this->arUsr['SECOND_NAME'];
        $queryData['fields']["BIRTHDATE"] = $this->arUsr['PERSONAL_BIRTHDAY']; // дата рождения
        $queryData['fields'][$this->ufields['cartNum']] = $this->arUsr['UF_CART_NUM']; // номер карты
        $queryData['fields'][$this->ufields['UF_OFFICES']] = $this->arUsr['UF_OFFICES']; // место получения карты
        $queryData['fields']["EMAIL"] = [["VALUE" => $this->arUsr['EMAIL'], "VALUE_TYPE" => $this->type_email]];
        $queryData['fields']["PHONE"] = [["VALUE" => $this->phone, "VALUE_TYPE" => $this->type_phone]];

        if (!empty($this->arUsr['UF_USER_STATUS'])) {
            $queryData['fields']["TYPE_ID"] = $this->contactType();
        }

        $contact_add = $this->executeHook($action, $queryData);

        return $contact_add;
    }

    /** Добавление компании в CRM */
    public function companyAdd($title = ''): array
    {
        $action = 'crm.company.add';
        $queryData = [
            "fields" => $this->step['PARTNER'],
            'params' => ["REGISTER_SONET_EVENT" => "Y"]
        ];
        $queryData['fields']['TITLE'] = $title;

        $company_add = $this->executeHook($action, $queryData);

        return $company_add;
    }

    /** Обновление контакта в CRM */
    public function contactUpdate($arCont = [], $del = false): array
    {
        $action = 'crm.contact.update';
        $queryData = [
            "id" => $arCont['result'][0]['ID'],
            "fields" => [],
            'params' => ["REGISTER_SONET_EVENT" => "Y"]
        ];
        if ($del) {
            switch ($this->arUsr['UF_USER_STATUS']) {
                case 'individ':
                case 'group':
                case 'notdogovor':
                    $key = $this->statusID['oldRSB'];
                    break;
                case 'agent':
                case 'stajer':
                    $key = $this->statusID['oldRealt'];
                    break;
            }
            $key_type = array_search($key, array_column($this->arStatus, 'ID'));
            $queryData['fields']["TYPE_ID"] = $this->arStatus[$key_type]['STATUS_ID'];
        } else {
            $queryData['fields'] = $this->step['KR'];
            $queryData['fields']["NAME"] = $this->arUsr['NAME'];
            $queryData['fields']["LAST_NAME"] = $this->arUsr['LAST_NAME'];
            $queryData['fields']["SECOND_NAME"] = $this->arUsr['SECOND_NAME'];
            $queryData['fields']["BIRTHDATE"] = $this->arUsr['PERSONAL_BIRTHDAY']; // дата рождения
            $queryData['fields'][$this->ufields['cartNum']] = $this->arUsr['UF_CART_NUM']; // номер карты
            $queryData['fields'][$this->ufields['UF_OFFICES']] = $this->arUsr['UF_OFFICES']; // место получения карты
            $queryData['fields'][$this->ufields['gmail']] = (empty($this->arUsr['UF_EMAIL_GMAIL'])) ? '' : $this->arUsr['UF_EMAIL_GMAIL']; // почта gmail

            $queryData['fields']["TYPE_ID"] = $this->contactType();

            if (!empty($this->arUsr['PERSONAL_MOBILE'])) { // основной телефон
                $this->phone = str_replace([" ", "(", ")", "-"], [""], $this->arUsr['PERSONAL_MOBILE']);
            }
            $dopPhone = str_replace([" ", "(", ")", "-"], [""], $this->arUsr['UF_PHONE_DOP']); //дополнительный телефон

            // проверяем основной телефон
            if (!empty($this->phone)) {
                // ищем совпадение телефона
                $key_phone_num = array_search($this->phone, array_column($arCont['result'][0]['PHONE'], 'VALUE'));
                if ($key_phone_num !== false) {
                    $arPhone = $arCont['result'][0]['PHONE'][$key_phone_num];
                    if ($arPhone['VALUE_TYPE'] != $this->type_phone) {
                        $arPhone['VALUE_TYPE'] = $this->type_phone;
                        $queryData['fields']['PHONE'][] = $arPhone;
                    }
                } else {
                    // ищем совпадение по типу телефона
                    $key_phone = array_search($this->type_phone, array_column($arCont['result'][0]['PHONE'], 'VALUE_TYPE'));
                    if ($key_phone !== false) {
                        $arPhone = $arCont['result'][0]['PHONE'][$key_phone];
                        $arPhone['VALUE'] = $this->phone;
                        $queryData['fields']['PHONE'][] = $arPhone;
                    } else {
                        $queryData['fields']['PHONE'][] = ['VALUE_TYPE' => $this->type_phone, 'VALUE' => $this->phone];
                    }
                }
            }

            // проверяем дополнительный телефон
            if (!empty($dopPhone) && $dopPhone != $this->phone) {
                $key_phone_dop = array_search($this->type_phone_dop, array_column($arCont['result'][0]['PHONE'], 'VALUE_TYPE'));
                if ($key_phone_dop !== false) {
                    $arPhoneDop = $arCont['result'][0]['PHONE'][$key_phone_dop];
                    $arPhoneDop['VALUE'] = $dopPhone;
                    $queryData['fields']['PHONE'][] = $arPhoneDop;
                } else {
                    $queryData['fields']['PHONE'][] = ['VALUE_TYPE' => $this->type_phone_dop, 'VALUE' => $dopPhone];
                }
            }

            // проверяем основной email
            $key_email_val = false;
            if (!empty($arCont['result'][0]['EMAIL']) && is_array($arCont['result'][0]['EMAIL']))
                $key_email_val = array_search($this->arUsr['EMAIL'], array_column($arCont['result'][0]['EMAIL'], 'VALUE'));
            if ($key_email_val !== false) {
                $arEmail = $arCont['result'][0]['EMAIL'][$key_email_val];
                if ($arEmail['VALUE_TYPE'] != $this->type_email) {
                    $arEmail['VALUE_TYPE'] = $this->type_email;
                    $queryData['fields']['EMAIL'][] = $arEmail;
                }
            } else {
                $key_email = false;
                if (!empty($arCont['result'][0]['EMAIL']) && is_array($arCont['result'][0]['EMAIL']))
                    $key_email = array_search($this->type_email, array_column($arCont['result'][0]['EMAIL'], 'VALUE_TYPE'));
                if ($key_email !== false) {
                    $arEmail = $arCont['result'][0]['EMAIL'][$key_email];
                    $arEmail['VALUE'] = $this->arUsr['EMAIL'];
                    $queryData['fields']['EMAIL'][] = $arEmail;
                } else {
                    $queryData['fields']['EMAIL'][] = ['VALUE_TYPE' => $this->type_email, 'VALUE' => $this->arUsr['EMAIL']];
                }
            }

            // проверяем корпоративный email
            if (!empty($this->arUsr['UF_EMAIL_CORP']) && $this->arUsr['UF_EMAIL_CORP'] != $this->arUsr['EMAIL']) {
                $key_email_dop = false;
                if (!empty($arCont['result'][0]['EMAIL']) && is_array($arCont['result'][0]['EMAIL']))
                    $key_email_dop = array_search($this->type_email_dop, array_column($arCont['result'][0]['EMAIL'], 'VALUE_TYPE'));
                if ($key_email_dop !== false) {
                    $arEmailDop = $arCont['result'][0]['EMAIL'][$key_email_dop];
                    $arEmailDop['VALUE'] = $this->arUsr['UF_EMAIL_CORP'];
                    $queryData['fields']['EMAIL'][] = $arEmailDop;
                } else {
                    $queryData['fields']['EMAIL'][] = ['VALUE_TYPE' => $this->type_email_dop, 'VALUE' => $this->arUsr['UF_EMAIL_CORP']];
                }
            }
        }
        $contact_update = $this->executeHook($action, $queryData);

        // удаляем контакт из компании
        if ($del && $contact_update['result']) {
            $queryDataDel = [
                "id" => $arCont['result'][0]['COMPANY_ID'],
                "fields" => ['CONTACT_ID' => $arCont['result'][0]['ID']],
                'params' => ["REGISTER_SONET_EVENT" => "Y"]
            ];
            $contact_del_company = $this->executeHook('crm.company.contact.delete', $queryDataDel);
        }

        $contact_update['res'] = 'Существующий контакт был изменен';

        return $contact_update;
    }

    public function contactUpdateCart($contID = ''): array
    {
        $action = 'crm.contact.update';
        $queryData = [
            "id" => $contID,
            "fields" => []
        ];
        $queryData['fields'][$this->ufields['cartNum']] = $this->arUsr['UF_CART_NUM'];

        $contact_update_cart = $this->executeHook($action, $queryData);

        return $contact_update_cart;
    }

    public function contactType(): array
    {
        $status_id = false;
        $key = 'Не определен';
        switch ($this->arUsr['UF_USER_STATUS']) {
            case 'individ':
                $key = $this->statusID['personRSB'];
                break;
            case 'group':
                $key = $this->statusID['groupRSB'];
                break;
            case 'agent':
                $key = $this->statusID['sotrudRSB'];
                break;
            case 'stajer':
                $key = $this->statusID['stajerRSB'];
                break;
            case 'kandidat':
                $key = $this->statusID['kandidat'];
                break;
            case 'otkaz':
                $key = $this->statusID['kandidatOtkaz'];
                break;
            default:
                $key = $this->statusID['kr'];
        }
        // если начало расторжения
        if (in_array(16, CUser::GetUserGroup($this->uid))) {
            $key = $this->statusID['rastorjenie'];
        }

        if (is_array($this->arStatus)) {
            $key_type = array_search($key, array_column($this->arStatus, 'ID'));
            $status_id = $this->arStatus[$key_type]['STATUS_ID'];
        }

        return $status_id;
    }

    public function contactAddCompany($contID = '', $compID = ''): array
    {
        $action = 'crm.contact.update';
        $queryData = [
            "id" => $contID,
            "fields" => []
        ];
        $queryData['fields']['COMPANY_IDS'] = [$compID];
        //$queryData['fields']['COMPANY_ID'] = $compID;
        $queryData['fields']['TYPE_ID'] = $this->contactType();

        $contact_update_cart = $this->executeHook($action, $queryData);

        return $contact_update_cart;
    }

    public function executeHook($action = '', $params = []): array
    {
        $queryURL = $this->outhURL . $action;
        $queryData = http_build_query($params);

        $curl = curl_init();
        curl_setopt_array($curl, [
            CURLOPT_SSL_VERIFYPEER => 1,
            CURLOPT_POST => 1,
            CURLOPT_HEADER => 0,
            CURLOPT_RETURNTRANSFER => 1,
            CURLOPT_URL => $queryURL,
            CURLOPT_POSTFIELDS => $queryData
        ]);

        $result = curl_exec($curl);
        curl_close($curl);

        return json_decode($result, true);
    }

    /** этап регистрации карты риэлтора */
    public function stepKR(): array
    {
        $contact_check = $this->contactCheck();
        $res = $contact_check['res'];
        if ($contact_check['total'] == 0) {
            $res = $this->contactAdd();
        } elseif (!empty($contact_check['result'])) {
            $res = $this->contactUpdate($contact_check);
        }

        return $res;
    }

    /**
     * этап добавления/редактирования/удаления бизнес-единицы
     * @param string $title
     * @param string $id ид компании
     * @param string $action add/update/del
     * @return mixed
     */
    public function stepPartner($title = '', $id = '', $action = '')
    {
        $this->step['PARTNER']['OPENED'] = ($action == 'add' || $action == 'update') ? 'Y' : 'N';

        if (!empty($title) && $action == 'add') {
            $companyAdd = $this->companyAdd($title);
            if (!empty($companyAdd['result'])) {
                return $companyAdd['result'];
            }
        }

        if (!empty($id) && $action == 'del') {
            $key_comp_type = array_search($this->statusID['oldPartner'], array_column($this->arStatus, 'ID'));
            $this->step['PARTNER']['COMPANY_TYPE'] = $this->arStatus[$key_comp_type]['STATUS_ID']; // тип компании
            $action = 'crm.company.update';
            $queryData = [
                "id" => $id,
                "fields" => $this->step['PARTNER'],
                'params' => ["REGISTER_SONET_EVENT" => "Y"]
            ];

            $company_del = $this->executeHook($action, $queryData);

            return $company_del;
        }

        if (!empty($title) && !empty($id) && $action == 'update') {
            $action = 'crm.company.update';
            $queryData = [
                "id" => $id,
                "fields" => $this->step['PARTNER'],
                'params' => ["REGISTER_SONET_EVENT" => "Y"]
            ];
            $queryData['fields']['TITLE'] = $title;

            $company_update = $this->executeHook($action, $queryData);

            return $company_update;
        }
    }

    /**
     * привязываем контакт к компании
     * @param string $companyID id компании
     * @return array
     */
    public function stepContactInCompany($companyID = '')
    {
        $res = $this->contactCheckCart(); // ищем контакт по номеру карты

        if ($res['total'] > 0) { //добавляем контакт в компанию
            $res = $this->contactAddCompany($res['result'][0]['ID'], $companyID);
        } else { // ищем контакт по телефону и емайлу
            $contact_check = $this->contactCheck();
            if ($contact_check['total'] == 0) { // добавляем контакт
                $res = $this->contactAdd();
                if (!empty($res['result'])) {
                    $this->contactAddCompany($res['result'], $companyID);
                }
            } elseif (!empty($contact_check['result'])) { // добавляем номер карты риэлтора
                $res = $this->contactUpdateCart($contact_check['result'][0]['ID']);
                $this->contactAddCompany($contact_check['result'][0]['ID'], $companyID);
            }
        }

        return $res;
    }

    /**
     * изменение и удаление резидента в рис.рф
     * @param bool $del перевод статуса в Бывший
     * @return array
     * @throws LoaderException
     */
    public function stepContactUpdate($del = false)
    {

        $res = $this->contactCheckCart(); // ищем контакт по номеру карты

        if ($res['total'] > 0) { //обновляем свойства контакта
            $res = $this->contactUpdate($res, $del);
        }

        return $res;
    }

}
