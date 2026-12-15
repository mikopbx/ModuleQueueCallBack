<?php
/**
 * Copyright © MIKO LLC - All Rights Reserved
 * Unauthorized copying of this file, via any medium is strictly prohibited
 * Proprietary and confidential
 * Written by Alexey Portnov, 11 2018
 */
namespace Modules\ModuleQueueCallBack\App\Controllers;
use MikoPBX\AdminCabinet\Controllers\BaseController;
use MikoPBX\Common\Models\CallQueues;
use MikoPBX\Common\Models\SoundFiles;
use MikoPBX\Modules\PbxExtensionUtils;
use Modules\ModuleQueueCallBack\App\Forms\ModuleQueueCallBackForm;
use Modules\ModuleQueueCallBack\bin\ConnectorDB;

class ModuleQueueCallBackController extends BaseController
{
    private $moduleUniqueID = 'ModuleQueueCallBack';
    private $moduleDir;

    /** Поля настроек для формы (как в модели ModuleQueueCallBack). */
    private const SETTINGS_FIELDS = [
        'id', 'peer_number', 'count_calls', 'call_billsec',
        'delta_no_answered_calls', 'alert_for_user', 'annonce_order_ok', 'delay',
    ];

    /**
     * Basic initial class
     */
    public function initialize(): void
    {
        $this->moduleDir           = PbxExtensionUtils::getModuleDir($this->moduleUniqueID);
       // $this->view->logoImagePath = "{$this->url->get()}assets/img/cache/{$this->moduleUniqueID}/logo.png";
        $this->view->submitMode    = null;
        parent::initialize();
    }

    /**
     * Index page controller
     */
    public function indexAction(): void
    {

        $footerCollection = $this->assets->collection('footerJS');
        $footerCollection->addJs('js/pbx/main/form.js', true);
        $footerCollection->addJs('js/vendor/datatable/dataTables.semanticui.js', true);
        $footerCollection->addJs("js/cache/{$this->moduleUniqueID}/module-queue-call-back-index.js", true);
        $footerCollection->addJs('js/vendor/jquery.tablednd.min.js', true);

        $headerCollectionCSS = $this->assets->collection('headerCSS');
        $headerCollectionCSS->addCss("css/cache/{$this->moduleUniqueID}/module-queue-call-back.css", true);
        $headerCollectionCSS->addCss('css/vendor/datatable/dataTables.semanticui.min.css', true);

        // module.db читает только ConnectorDB. Форме нужен объект со свойствами,
        // модель для этого не требуется.
        $settings = (object)array_fill_keys(self::SETTINGS_FIELDS, null);
        $response = ConnectorDB::invoke('getSettings', [], true, 20);
        if (empty($response['result'])) {
            $this->flash->error('ConnectorDB worker unavailable');
        }
        foreach (($response['data'] ?? []) as $key => $value) {
            $settings->$key = $value;
        }

        $options = [];
        $sounds = SoundFiles::find();
        $soundsList = [];
        /** @var SoundFiles $sound */
        foreach ($sounds as $sound){
            // Phalcon 5 Select экранирует текст option: передаём текст без HTML,
            // иконку добавляет JS (module-queue-call-back-index.js, initSoundDropdowns).
            $soundsList[$sound->id] = trim(html_entity_decode(strip_tags($sound->getRepresent()), ENT_QUOTES, 'UTF-8'));
        }
        $options['sounds']=$soundsList;
        $options['queues']=CallQueues::find(['columns' => ['id', 'name']]);

        $this->view->form = new ModuleQueueCallBackForm($settings, $options);
        $this->view->pick("{$this->moduleDir}/App/Views/index");
        // Список выбора очередей.
        $this->view->queues = $options['queues'];
    }

    /**
     * Save settings AJAX action
     */
    public function saveAction() :void
    {
        if ( ! $this->request->isPost()) {
            return;
        }
        $data   = $this->request->getPost();
        // Запись в module.db — только через ConnectorDB (единый писатель).
        $result = ConnectorDB::invoke('saveSettings', [$data], true, 20);
        if (!empty($result['result'])) {
            $this->flash->success($this->translation->_('ms_SuccessfulSaved'));
            $this->view->success = true;
        } else {
            $errors = $result['messages'] ?? [];
            if (empty($errors)) {
                $errors[] = 'ConnectorDB worker unavailable';
            }
            $this->flash->error(implode('<br>', $errors));
            $this->view->success = false;
        }
    }

    /**
     * Методы работы с таблицами.
     */

    public function getTablesDescriptionAction(): void
    {
        $this->view->data = $this->getTablesDescription();
    }

    /**
     * Получение строк таблицы.
     */
    public function getNewRecordsAction(): void
    {
        $currentPage                 = $this->request->getPost('draw');
        $table                       = $this->request->get('table');
        $this->view->draw            = $currentPage;
        $this->view->recordsTotal    = 0;
        $this->view->recordsFiltered = 0;
        $this->view->data            = [];

        $descriptions = $this->getTablesDescription();
        if(!isset($descriptions[$table])){
            return;
        }
        $className = $this->getClassName($table);
        if(!empty($className)){
            // Чтение через ConnectorDB (сортировка по priority — там же).
            $response   = ConnectorDB::invoke('getTableRecords', [$table], true, 20);
            if (empty($response['result'])) {
                // Не показываем пустую таблицу: админ решит, что список потерян, и добавит дубли.
                $this->flash->error('ConnectorDB worker unavailable');
                $this->view->success = false;
                return;
            }
            $allRecords = $response['data'] ?? [];
            $records    = [];
            $emptyRow   = [
                'rowIcon'  =>  $descriptions[$table]['cols']['rowIcon']['icon']??'',
                'DT_RowId' => 'TEMPLATE'
            ];
            foreach ($descriptions[$table]['cols'] as $key => $metadata) {
                if('rowIcon' !== $key){
                    $emptyRow[$key] = '';
                }
            }
            $records[] = $emptyRow;
            foreach ($allRecords as $rowData){
                $tmpData = [];
                $tmpData['DT_RowId'] =  $rowData['id'];
                foreach ($descriptions[$table]['cols'] as $key => $metadata){
                    if('rowIcon' === $key){
                        $tmpData[$key] = $metadata['icon']??'';
                    }elseif('delButton' === $key){
                        $tmpData[$key] = '';
                    }elseif(isset($rowData[$key])){
                        $tmpData[$key] =  $rowData[$key];
                    }
                }
                $records[] = $tmpData;
            }
            $this->view->data      = $records;
        }
    }

    /**
     * Delete table record
     */
    public function deleteAction(): void
    {
        $table = $this->request->get('table');
        $id    = $this->request->get('id');
        // Whitelist таблиц проверяется в ConnectorDB.
        $result = ConnectorDB::invoke('deleteRow', [$table, $id], true, 20);
        if (empty($result['result'])) {
            $errors = $result['messages'] ?? [];
            if (empty($errors)) {
                $errors[] = 'ConnectorDB worker unavailable';
            }
            $this->flash->error(implode('<br>', $errors));
            $this->view->success = false;
            return;
        }
        $this->view->success = true;
    }

    /**
     * Возвращает метаданные таблицы.
     * @return array
     */
    private function getTablesDescription():array
    {
        $description['ModuleQueueList'] = [
            'cols' => [
                'rowIcon'    => ['header' => '',         'class' => 'collapsing', 'icon' => ''],
                'priority'   => ['header' => '',         'class' => 'collapsing'],
                'idQueue'    => ['header' => 'Очередь',  'class' => 'ten wide', 'select' => 'queues-list'],
                'delButton'  => ['header' => '',         'class' => 'collapsing']
            ],
            'ajaxUrl' => '/getNewRecords',
            'icon' => 'user',
            'needDelButton' => true
        ];
        return $description;
    }

    /**
     * Обновление данных в таблице.
     */
    public function saveTableDataAction():void
    {
        $data       = $this->request->getPost();
        $tableName  = $data['pbx-table-id']??'';

        $className = $this->getClassName($tableName);
        if(empty($className)){
            return;
        }
        $rowId      = $data['pbx-row-id']??'';
        if(empty($rowId)){
            $this->view->success = false;
            return;
        }
        // Запись — через ConnectorDB; поддержка только ModuleQueueList.
        if($tableName !== 'ModuleQueueList'){
            $this->view->success = false;
            return;
        }
        $result = ConnectorDB::invoke('saveQueueListRow', [$rowId, $data], true, 20);
        if (empty($result['result'])) {
            $errors = $result['messages'] ?? [];
            if (empty($errors)) {
                $errors[] = 'ConnectorDB worker unavailable';
            }
            $this->flash->error(implode('<br>', $errors));
            $this->view->success = false;
            return;
        }

        $this->view->data = [
            'pbx-row-id'   => $rowId,
            'newId'        => $result['data']['newId'] ?? $rowId,
            'pbx-table-id' => $data['pbx-table-id'],
        ];
        $this->view->success = true;
    }

    /**
     * Получение имени класса по имени таблицы
     * @param $tableName
     * @return string
     */
    private function getClassName($tableName):string
    {
        if(empty($tableName)){
            return '';
        }
        $className = "Modules\ModuleQueueCallBack\Models\\$tableName";
        if(!class_exists($className)){
            $className = '';
        }
        return $className;
    }

    /**
     * Changes rules priority
     *
     */
    public function changePriorityAction(): void
    {
        $this->view->disable();
        $result = true;

        if ( ! $this->request->isPost()) {
            return;
        }
        $priorityTable = $this->request->getPost();
        $tableName     = $this->request->get('table');
        $className = $this->getClassName($tableName);
        if(empty($className)){
            echo "table not found -- $tableName --";
            return;
        }
        $rpcResult = ConnectorDB::invoke('changePriority', [$tableName, $priorityTable], true, 20);
        $result    = !empty($rpcResult['result']);
        echo json_encode($result);
    }
}