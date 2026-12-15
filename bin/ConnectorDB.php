<?php
/*
 * MikoPBX - free phone system for small business
 * Copyright © 2017-2026 Alexey Portnov and Nikolay Beketov
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation; either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License along with this program.
 * If not, see <https://www.gnu.org/licenses/>.
 */

namespace Modules\ModuleQueueCallBack\bin;

use MikoPBX\Core\System\BeanstalkClient;
use MikoPBX\Core\System\Util;
use MikoPBX\Core\Workers\WorkerBase;
use MikoPBX\PBXCoreREST\Lib\PBXApiResult;
use Modules\ModuleQueueCallBack\Lib\Logger;
use Modules\ModuleQueueCallBack\Lib\MikoPBXVersion;
use Modules\ModuleQueueCallBack\Models\ModuleQueueCallBack;
use Modules\ModuleQueueCallBack\Models\ModuleQueueCallBackOrder;
use Modules\ModuleQueueCallBack\Models\ModuleQueueList;
use Throwable;

require_once 'Globals.php';

/**
 * Единственный процесс, работающий с module.db (образец — ModuleAutoDialer/bin/ConnectorDB.php).
 * Dialer (cron), CallbackRegistrar (AGI), контроллер админки и хуки QueueCallBackConf
 * читают и пишут только через invoke(). module.db работает в journal_mode=delete:
 * читатель в другом процессе держит SHARED-блокировку и блокирует commit писателя
 * ("database is locked"). Чтения здесь всегда полностью материализуются (toArray),
 * курсор не остаётся открытым.
 */
class ConnectorDB extends WorkerBase
{
    private const SAVE_RETRIES       = 5;
    private const SAVE_RETRY_PAUSE_US = 300000;

    private const ALLOWED_IPC_METHODS = [
        // запись
        'createMissedOrders', 'closeOrder', 'registerIvrOrder',
        'saveSettings', 'saveQueueListRow', 'deleteRow', 'changePriority',
        // чтение
        'getSettings', 'getOpenOrders', 'getQueueList', 'getTableRecords',
    ];

    /** Таблицы, которые разрешено менять/удалять через IPC из админки. */
    private const ALLOWED_TABLES = [
        'ModuleQueueList'          => ModuleQueueList::class,
        'ModuleQueueCallBackOrder' => ModuleQueueCallBackOrder::class,
    ];

    private Logger $logger;

    /**
     * Starts the listener worker.
     * @param array $argv
     */
    public function start(array $argv): void
    {
        $this->logger = new Logger('ConnectorDB');
        $this->logger->writeInfo('Starting...');
        // Spool-каталог создаёт root-воркер с правами www: веб-процесс сам создать его не может.
        Util::mwMkdir(self::spoolDir(), true);
        $this->cleanupSpool();
        $beanstalk = new BeanstalkClient(self::class);
        $beanstalk->subscribe(self::class, [$this, 'onEvents']);
        $beanstalk->subscribe($this->makePingTubeName(self::class), [$this, 'pingCallBack']);
        while ($this->needRestart === false) {
            $beanstalk->wait();
            if (time() - $this->lastSpoolCleanup > self::SPOOL_CLEANUP_INTERVAL) {
                $this->cleanupSpool();
            }
        }
    }

    private const SPOOL_CLEANUP_INTERVAL = 600;
    private const SPOOL_FILE_MAX_AGE     = 600;
    private int $lastSpoolCleanup = 0;

    /**
     * Удаляет забытые temp-файлы spool-каталога: ответы, которые клиент не забрал
     * (таймаут invoke), и запросы старше SPOOL_FILE_MAX_AGE. В них номера клиентов.
     */
    private function cleanupSpool(): void
    {
        $this->lastSpoolCleanup = time();
        $border = time() - self::SPOOL_FILE_MAX_AGE;
        // Кэш хуков раньше лежал в spool (hook-cache-*.json) — теперь в отдельном
        // каталоге root. Старые копии удаляем, недописанные временные — тоже.
        $legacy = glob(self::spoolDir() . '/hook-cache-*.json') ?: [];
        $hookDir = self::hookCacheDir();
        $stale = $hookDir === '' ? [] : (glob($hookDir . '/hookcache-*') ?: []);
        foreach (array_merge($legacy, $stale) as $file) {
            if (is_link($file) || is_file($file)) {
                @unlink($file);
            }
        }
        $files = glob(self::spoolDir() . '/temp-*');
        if (!is_array($files)) {
            return;
        }
        foreach ($files as $file) {
            if (!is_link($file) && is_file($file) && filemtime($file) < $border) {
                @unlink($file);
            }
        }
    }

    /**
     * @param BeanstalkClient $message
     */
    public function pingCallBack(BeanstalkClient $message): void
    {
        parent::pingCallBack($message);
    }

    /**
     * Handles the received signal.
     * @param int $signal
     */
    public function signalHandler(int $signal): void
    {
        parent::signalHandler($signal);
        $title = cli_get_process_title();
        if (strncmp($title, 'SHUTDOWN_', 9) !== 0) {
            cli_set_process_title('SHUTDOWN_' . $title);
        }
    }

    /**
     * Диспетчер IPC-запросов. Исключение в методе не должно ронять воркер.
     * @param BeanstalkClient $tube
     */
    public function onEvents($tube): void
    {
        $data = [];
        try {
            $pathToData = $tube->getBody();
            // Тело задачи — путь к payload-файлу. Принимаем только регулярные
            // temp-файлы из spool-каталога IPC (не произвольный путь, не симлинк),
            // чтобы производитель в тубу не мог удалить чужой файл.
            if (is_string($pathToData) && $this->isAllowedPayloadPath($pathToData)) {
                $data = json_decode(file_get_contents($pathToData), true, 512, JSON_THROW_ON_ERROR);
                unlink($pathToData);
            }
        } catch (Throwable $e) {
            return;
        }
        if (($data['action'] ?? '') !== 'invoke') {
            return;
        }
        $funcName = $data['function'] ?? '';
        if (!in_array($funcName, self::ALLOWED_IPC_METHODS, true) || !method_exists($this, $funcName)) {
            return;
        }
        try {
            $args = $data['args'] ?? [];
            $res_data = count($args) === 0 ? $this->$funcName() : $this->$funcName(...$args);
        } catch (Throwable $e) {
            $this->logger->writeError(['action' => $funcName, 'exception' => $e->getMessage()]);
            $res = new PBXApiResult();
            $res->messages[] = $e->getMessage();
            $res_data = $res->getResult();
        }
        if ($res_data instanceof PBXApiResult) {
            $res_data = $res_data->getResult();
        }
        if (isset($data['need-ret'])) {
            $tube->reply(self::packReply($res_data));
        }
    }

    /** Префикс ответа, переданного через файл (лимит размера задачи beanstalkd ~64 КБ). */
    private const REPLY_FILE_PREFIX = 'qcb-file:';
    private const REPLY_INLINE_MAX  = 60000;

    /**
     * Сериализует ответ; большой ответ кладёт в temp-файл и возвращает ссылку на него.
     * @param mixed $data
     * @return string
     */
    private static function packReply($data): string
    {
        $serialized = serialize($data);
        if (strlen($serialized) <= self::REPLY_INLINE_MAX) {
            return $serialized;
        }
        $path = self::writeSpoolFile($serialized);
        return $path === '' ? serialize([]) : self::REPLY_FILE_PREFIX . $path;
    }

    /**
     * Обратное к packReply(): читает и удаляет файл ответа при необходимости.
     * @param string $reply
     * @return string сериализованные данные
     */
    private static function unpackReply(string $reply): string
    {
        if (strpos($reply, self::REPLY_FILE_PREFIX) !== 0) {
            return $reply;
        }
        $path = substr($reply, strlen(self::REPLY_FILE_PREFIX));
        if (dirname($path) !== self::spoolDir() || is_link($path) || !is_file($path)
            || strpos(basename($path), 'temp-') !== 0) {
            return '';
        }
        $content = (string)file_get_contents($path);
        unlink($path);
        return $content;
    }

    /**
     * Создание заявок по пропущенным из CDR. Дедупликация:
     * - пока по номеру есть открытая заявка (count_calls > 0), новая не создаётся —
     *   собственные плечи перезвона в CDR (src_num=номер клиента, BUSY) не должны
     *   порождать новые заявки;
     * - заявка по исходному звонку (link_src_call) уже была, даже закрытая, — повторно
     *   не создаём (строка пропущенного ещё в окне сканирования после закрытия заявки);
     * - по номеру есть заявка с date_src_call в окне сканирования (даже закрытая) —
     *   не создаём. Это подавление переживает закрытие исходной заявки и гасит
     *   BUSY-плечи самого перезвона (иной link_src_call), пока они в окне.
     * Идемпотентно: при отказе следующий проход Dialer повторит кандидатов.
     * @param array  $orders список ['number','date_src_call','link_src_call','count_calls']
     * @param string $cutoff граница окна сканирования CDR (Y-m-d H:i), '' — не проверять
     * @return array
     */
    public function createMissedOrders(array $orders, $cutoff = ''): array
    {
        $res = new PBXApiResult();
        $created = 0;
        $skipped = 0;
        $failed = 0;
        $cutoff = (string)$cutoff;
        foreach ($orders as $data) {
            $number = (string)($data['number'] ?? '');
            $countCalls = (int)($data['count_calls'] ?? 0);
            if ($number === '' || $countCalls <= 0) {
                continue;
            }
            // Пропуск, если по номеру есть: открытая заявка; заявка с этим исходным
            // звонком (link_src_call); либо любая заявка с date_src_call в окне сканирования.
            $link = (string)($data['link_src_call'] ?? '');
            $conditions = 'number=:number: AND (count_calls > 0';
            $bind = ['number' => $number];
            if ($link !== '') {
                $conditions .= ' OR link_src_call=:link:';
                $bind['link'] = $link;
            }
            if ($cutoff !== '') {
                $conditions .= ' OR date_src_call>:cutoff:';
                $bind['cutoff'] = $cutoff;
            }
            $conditions .= ')';
            $existing = ModuleQueueCallBackOrder::findFirst([
                $conditions,
                'bind' => $bind,
            ]);
            if ($existing) {
                $skipped++;
                continue;
            }
            $order = new ModuleQueueCallBackOrder();
            $order->number        = $number;
            $order->date_src_call = (string)($data['date_src_call'] ?? '');
            $order->link_src_call = (string)($data['link_src_call'] ?? '');
            $order->count_calls   = $countCalls;
            $order->last_result   = '';
            $order->source        = ModuleQueueCallBackOrder::SOURCE_MISSED;
            if ($this->saveWithRetry($order)) {
                $created++;
            } else {
                $failed++;
                $this->logger->writeError(['action' => __FUNCTION__, 'number' => $number]);
            }
        }
        // Отказ сохранения хотя бы одной заявки — success=false, чтобы Dialer залогировал
        // неполную регистрацию; следующий проход повторит кандидатов (идемпотентно).
        $res->success = ($failed === 0);
        $res->data = ['created' => $created, 'skipped' => $skipped, 'failed' => $failed];
        if ($failed > 0) {
            $res->messages[] = $failed . ' order(s) failed to save';
        }
        return $res->getResult();
    }

    /**
     * Закрытие заявки: -1 (дозвонились/исчерпаны попытки) или -3 (устарела).
     * Идемпотентно; не трогает уже закрытую заявку и заявку, обновлённую через IVR
     * после чтения Dialer (сравнение date_src_call).
     * @param int    $id
     * @param int    $status
     * @param string $dateSrcCall ожидаемое значение date_src_call ('' — не проверять)
     * @return array
     */
    public function closeOrder($id, $status, $dateSrcCall = ''): array
    {
        $res = new PBXApiResult();
        $status = (int)$status;
        if (!in_array($status, [-1, -3], true)) {
            $res->messages[] = 'invalid status';
            return $res->getResult();
        }
        /** @var ModuleQueueCallBackOrder|null $order */
        $order = ModuleQueueCallBackOrder::findFirst(['id=:id:', 'bind' => ['id' => (int)$id]]);
        if (!$order || (int)$order->count_calls <= 0) {
            // Уже удалена или закрыта — успех (идемпотентность).
            $res->success = true;
            return $res->getResult();
        }
        if ($dateSrcCall !== '' && (string)$order->date_src_call !== (string)$dateSrcCall) {
            // Заявку обновили (например, клиент снова нажал 1) — не закрываем.
            $res->success = true;
            $res->data = ['skipped' => true];
            return $res->getResult();
        }
        $order->count_calls = $status;
        $res->success = $this->saveWithRetry($order);
        if (!$res->success) {
            $res->messages[] = 'save failed';
            $this->logger->writeError(['action' => __FUNCTION__, 'id' => $id, 'status' => $status]);
        }
        return $res->getResult();
    }

    /**
     * Заявка по кнопке 1 в очереди (AGI CallbackRegistrar).
     * Семантика прежняя: переиспользуется заявка с count_calls<>-1, иначе создаётся новая.
     * @param string $number
     * @param string $linkedid
     * @return array
     */
    public function registerIvrOrder($number, $linkedid): array
    {
        $res = new PBXApiResult();
        $number = (string)$number;
        if ($number === '') {
            $res->messages[] = 'empty number';
            return $res->getResult();
        }
        /** @var ModuleQueueCallBack $settings */
        $settings = ModuleQueueCallBack::findFirst();
        $countCalls = (int)($settings->count_calls ?? 0);
        if ($countCalls <= 0) {
            $countCalls = 5;
        }
        /** @var ModuleQueueCallBackOrder|null $order */
        $order = ModuleQueueCallBackOrder::findFirst([
            'number=:number: AND count_calls<>-1',
            'bind' => ['number' => $number],
        ]);
        if (!$order) {
            $order = new ModuleQueueCallBackOrder();
            $order->number = $number;
        }
        $order->date_src_call = Util::getNowDate();
        $order->link_src_call = (string)$linkedid;
        $order->count_calls   = $countCalls;
        $order->last_result   = '';
        $order->source        = ModuleQueueCallBackOrder::SOURCE_IVR;
        $res->success = $this->saveWithRetry($order);
        if (!$res->success) {
            $res->messages[] = 'save failed';
            $this->logger->writeError(['action' => __FUNCTION__, 'number' => $number]);
        }
        return $res->getResult();
    }

    /**
     * Сохранение настроек модуля (контроллер saveAction).
     * Семантика прежняя: отсутствующие в запросе поля очищаются.
     * @param array $data
     * @return array
     */
    public function saveSettings(array $data): array
    {
        $res = new PBXApiResult();
        /** @var ModuleQueueCallBack|null $record */
        $record = ModuleQueueCallBack::findFirst();
        if (!$record) {
            $record = new ModuleQueueCallBack();
        } elseif ((string)($data['id'] ?? '') !== (string)$record->id) {
            // Форма открыта, когда настройки не прочитались (пустой hidden id):
            // сохранение затёрло бы очередь и звуки пустыми значениями.
            $res->messages[] = 'Settings were not loaded, reload the page';
            return $res->getResult();
        }
        foreach ($record as $key => $value) {
            if ($key === 'id') {
                continue;
            }
            $record->$key = array_key_exists($key, $data) ? $data[$key] : '';
        }
        $res->success = $this->saveWithRetry($record);
        if (!$res->success) {
            $res->messages = $this->modelMessages($record);
        }
        return $res->getResult();
    }

    /**
     * Строка списка очередей (контроллер saveTableDataAction).
     * @param mixed $rowId
     * @param array $data
     * @return array
     */
    public function saveQueueListRow($rowId, array $data): array
    {
        $res = new PBXApiResult();
        /** @var ModuleQueueList|null $rowData */
        $rowData = ModuleQueueList::findFirst(['id=:id:', 'bind' => ['id' => $rowId]]);
        if (!$rowData) {
            $rowData = new ModuleQueueList();
        }
        foreach ($rowData as $key => $value) {
            if ($key === 'id') {
                continue;
            }
            if (array_key_exists($key, $data)) {
                $rowData->writeAttribute($key, $data[$key]);
            }
        }
        $res->success = $this->saveWithRetry($rowData);
        if ($res->success) {
            $res->data = ['newId' => $rowData->id];
        } else {
            $res->messages = $this->modelMessages($rowData);
        }
        return $res->getResult();
    }

    /**
     * Удаление строки таблицы (контроллер deleteAction). Только whitelist-таблицы.
     * @param string $table
     * @param mixed  $id
     * @return array
     */
    public function deleteRow($table, $id): array
    {
        $res = new PBXApiResult();
        if (!isset(self::ALLOWED_TABLES[$table])) {
            $res->messages[] = 'table not allowed';
            return $res->getResult();
        }
        $className = self::ALLOWED_TABLES[$table];
        $record = $className::findFirst(['id=:id:', 'bind' => ['id' => (int)$id]]);
        if (!$record) {
            $res->success = true;
            return $res->getResult();
        }
        $res->success = $this->deleteWithRetry($record);
        if (!$res->success) {
            $res->messages = $this->modelMessages($record);
        }
        return $res->getResult();
    }

    /**
     * Сортировка строк (контроллер changePriorityAction).
     * @param string $table
     * @param array  $priorities [id => priority]
     * @return array
     */
    public function changePriority($table, array $priorities): array
    {
        $res = new PBXApiResult();
        if (!isset(self::ALLOWED_TABLES[$table])) {
            $res->messages[] = 'table not allowed';
            return $res->getResult();
        }
        $className = self::ALLOWED_TABLES[$table];
        $success = true;
        foreach ($className::find() as $rule) {
            if (array_key_exists($rule->id, $priorities)) {
                $rule->priority = $priorities[$rule->id];
                $success = $this->saveWithRetry($rule) && $success;
            }
        }
        $res->success = $success;
        return $res->getResult();
    }

    // **************************************************************
    // ЧТЕНИЕ (результат всегда массивом — курсор закрыт до возврата)

    /**
     * Настройки модуля. data = [] если записи нет.
     * @return array
     */
    public function getSettings(): array
    {
        $res = new PBXApiResult();
        $record = ModuleQueueCallBack::findFirst();
        $res->data = $record ? $record->toArray() : [];
        $res->success = true;
        return $res->getResult();
    }

    /**
     * Открытые заявки (count_calls > 0).
     * @return array
     */
    public function getOpenOrders(): array
    {
        $res = new PBXApiResult();
        $res->data = ModuleQueueCallBackOrder::find([
            'count_calls > 0',
            'order' => 'id',
        ])->toArray();
        $res->success = true;
        return $res->getResult();
    }

    /**
     * Список очередей с callback-меню.
     * @return array
     */
    public function getQueueList(): array
    {
        $res = new PBXApiResult();
        $res->data = ModuleQueueList::find(['order' => 'priority'])->toArray();
        $res->success = true;
        return $res->getResult();
    }

    /**
     * Записи таблицы для админки (только whitelist).
     * @param string $table
     * @return array
     */
    public function getTableRecords($table): array
    {
        $res = new PBXApiResult();
        if (!isset(self::ALLOWED_TABLES[$table])) {
            $res->messages[] = 'table not allowed';
            return $res->getResult();
        }
        $className = self::ALLOWED_TABLES[$table];
        $filter = [];
        if (property_exists($className, 'priority')) {
            $filter['order'] = 'priority';
        }
        $res->data = $className::find($filter)->toArray();
        $res->success = true;
        return $res->getResult();
    }

    /**
     * save() с ретраями: транзиентная блокировка SQLite не должна ронять процесс.
     * @param \Phalcon\Mvc\Model $model
     * @return bool
     */
    private function saveWithRetry($model): bool
    {
        for ($i = 1; $i <= self::SAVE_RETRIES; $i++) {
            try {
                if ($model->save()) {
                    return true;
                }
            } catch (Throwable $e) {
                $this->logger->writeError(['action' => 'save', 'attempt' => $i, 'error' => $e->getMessage()]);
            }
            usleep(self::SAVE_RETRY_PAUSE_US);
        }
        $this->logger->writeError(['action' => 'save', 'messages' => $this->modelMessages($model)]);
        return false;
    }

    /**
     * delete() с ретраями.
     * @param \Phalcon\Mvc\Model $model
     * @return bool
     */
    private function deleteWithRetry($model): bool
    {
        for ($i = 1; $i <= self::SAVE_RETRIES; $i++) {
            try {
                if ($model->delete()) {
                    return true;
                }
            } catch (Throwable $e) {
                $this->logger->writeError(['action' => 'delete', 'attempt' => $i, 'error' => $e->getMessage()]);
            }
            usleep(self::SAVE_RETRY_PAUSE_US);
        }
        return false;
    }

    /**
     * Сообщения модели в виде строк.
     * @param \Phalcon\Mvc\Model $model
     * @return array
     */
    private function modelMessages($model): array
    {
        $messages = [];
        try {
            foreach ($model->getMessages() as $message) {
                $messages[] = (string)$message;
            }
        } catch (Throwable $e) {
            $messages[] = $e->getMessage();
        }
        return $messages;
    }

    /**
     * Вызов метода воркера из другого процесса через Beanstalk IPC.
     * При отказе возвращает [] (retVal=true) или false (retVal=false) —
     * вызывающая сторона не должна падать; операции идемпотентны и повторятся.
     * @param string $function
     * @param array  $args
     * @param bool   $retVal
     * @param int    $timeout
     * @return array|bool|mixed
     */
    public static function invoke(string $function, array $args = [], bool $retVal = true, int $timeout = 20)
    {
        $req = [
            'action'   => 'invoke',
            'function' => $function,
            'args'     => $args,
        ];
        try {
            // Конструктор BeanstalkClient тоже может бросить (недоступен beanstalkd) —
            // держим его внутри try, чтобы отказ возвращал documented failure value.
            $client = new BeanstalkClient(self::class);
            if ($retVal) {
                $req['need-ret'] = true;
                $pathToData = self::saveInTmpFile($req);
                if ($pathToData === '') {
                    return [];
                }
                $result = $client->request($pathToData, $timeout);
                if (!is_string($result) || $result === '') {
                    return [];
                }
                $result = self::unpackReply($result);
                if ($result === '') {
                    return [];
                }
                $object = unserialize($result, ['allowed_classes' => false]);
                return is_array($object) ? $object : [];
            }
            $pathToData = self::saveInTmpFile($req);
            if ($pathToData === '') {
                return false;
            }
            $client->publish($pathToData);
            return true;
        } catch (Throwable $e) {
            Util::sysLogMsg('ConnectorDB', 'invoke ' . $function . ' failed: ' . $e->getMessage());
            return $retVal ? [] : false;
        }
    }

    /**
     * Запущен ли воркер. Нужен хукам ядра (генерация диалплана на загрузке,
     * включение модуля), которые вызываются, когда воркер ещё не стартовал.
     * @return bool
     */
    public static function isWorkerRunning(): bool
    {
        // Завершающийся воркер переименован в SHUTDOWN_<class> — его не считаем.
        $processesClass = '\MikoPBX\Core\System\Processes';
        if (class_exists($processesClass) && method_exists($processesClass, 'getPidOfProcess')) {
            $pid = $processesClass::getPidOfProcess(self::class, 'SHUTDOWN_');
        } else {
            $pid = Util::getPidOfProcess(self::class, 'SHUTDOWN_');
        }
        return trim((string)$pid) !== '';
    }

    /**
     * Чтение для хуков ядра (QueueCallBackConf). Правила, чтобы module.db открывал
     * только воркер:
     * - воркер запущен и ответил — данные из воркера, копия кладётся в кэш;
     * - воркер запущен, но не ответил (занят) — при $allowCache последняя копия из кэша
     *   (с записью в syslog), иначе null; БД в обоих случаях не трогаем;
     * - воркер не запущен (загрузка АТС, включение модуля) — $directRead().
     * Кэш допустим там, где устаревшие данные безвредны и исправятся сами (звуки
     * в диалплане). Для списка очередей кэш не годится: queues.conf применяется
     * один раз (changed='1') и молча остался бы без только что добавленной очереди.
     * @param string   $method      getSettings|getQueueList
     * @param callable $directRead  короткое полностью материализованное чтение
     * @param bool     $allowCache  можно ли вернуть кэш, если воркер не ответил
     * @param int      $timeout     ожидание ответа воркера, с
     * @return array|null null — данных нет
     */
    public static function readForHook(string $method, callable $directRead, bool $allowCache = true, int $timeout = 3): ?array
    {
        $cacheFile = self::hookCacheFile($method);
        if (self::isWorkerRunning()) {
            $response = self::invoke($method, [], true, $timeout);
            if (!empty($response['result'])) {
                $data = is_array($response['data'] ?? null) ? $response['data'] : [];
                self::writeHookCache($cacheFile, $data);
                return $data;
            }
            $cached = $allowCache ? self::readHookCache($cacheFile) : null;
            if ($cached !== null) {
                Util::sysLogMsg('ConnectorDB', "readForHook($method): worker did not answer in {$timeout}s, using cached copy");
                return $cached;
            }
            Util::sysLogMsg('ConnectorDB', "readForHook($method): worker did not answer in {$timeout}s, no data", LOG_ERR);
            return null;
        }
        $data = $directRead();
        $data = is_array($data) ? $data : [];
        self::writeHookCache($cacheFile, $data);
        return $data;
    }

    /**
     * Кэш хуков лежит НЕ в spool и не в core.tempDir (оба принадлежат www), а в
     * каталоге root 0700 внутри /var/run (root 755, как PID-файл Dialer).
     * Хуки работают под root: любая работа root по путям, где www может менять
     * записи каталога (в том числе родительского), гоняется с подменой файла
     * или самого каталога (симлинк, свой JSON). Здесь подменить нечего.
     * Если каталог не подтверждается как root 0700 (процесс не root) — кэш
     * не используется: ''. /var/run — tmpfs, кэш пропадает при перезагрузке.
     * @return string
     */
    private static function hookCacheDir(): string
    {
        $dir = '/var/run/ModuleQueueCallBack-hooks';
        if (!function_exists('posix_geteuid') || posix_geteuid() !== 0) {
            return '';
        }
        if (!file_exists($dir) && !is_link($dir)) {
            @mkdir($dir, 0700);
        }
        clearstatcache(true, $dir);
        if (is_link($dir) || !is_dir($dir) || fileowner($dir) !== 0
            || (fileperms($dir) & 0077) !== 0) {
            return '';
        }
        return $dir;
    }

    /**
     * @param string $method
     * @return string путь к файлу кэша или '' — кэш недоступен
     */
    private static function hookCacheFile(string $method): string
    {
        $dir = self::hookCacheDir();
        return $dir === '' ? '' : $dir . '/' . $method . '.json';
    }

    /**
     * @param string $cacheFile
     * @return array|null
     */
    private static function readHookCache(string $cacheFile): ?array
    {
        if ($cacheFile === '' || !is_file($cacheFile)) {
            return null;
        }
        $cached = json_decode((string)file_get_contents($cacheFile), true);
        return is_array($cached) ? $cached : null;
    }

    /**
     * Атомарная запись кэша в каталог root 0700: временный файл + rename(),
     * чтобы прерванная запись не оставила обрезанный кэш.
     * @param string $cacheFile
     * @param array  $data
     */
    private static function writeHookCache(string $cacheFile, array $data): void
    {
        if ($cacheFile === '') {
            return;
        }
        $json = json_encode($data);
        if ($json === false) {
            return;
        }
        $dir = dirname($cacheFile);
        $tmp = @tempnam($dir, 'hookcache-');
        if ($tmp === false) {
            return;
        }
        if (dirname($tmp) !== $dir || @file_put_contents($tmp, $json) === false) {
            @unlink($tmp);
            return;
        }
        if (!@rename($tmp, $cacheFile)) {
            @unlink($tmp);
        }
    }

    /**
     * Каталог spool-файлов IPC: core.tempDir/ModuleQueueCallBack.
     * Fallback — тоже собственный подкаталог, никогда не сам /tmp: mwMkdir(..., true)
     * рекурсивно меняет права и владельца каталога, даже если он уже существует.
     * @return string
     */
    private static function spoolDir(): string
    {
        $di = MikoPBXVersion::getDefaultDi();
        if ($di) {
            $tempDir = $di->getShared('config')->path('core.tempDir');
            if (!empty($tempDir)) {
                return rtrim($tempDir, '/') . '/ModuleQueueCallBack';
            }
        }
        return '/tmp/ModuleQueueCallBack';
    }

    /**
     * Путь payload допустим только если это регулярный temp-файл (не симлинк)
     * в spool-каталоге IPC или /tmp. Защита от удаления произвольного файла
     * производителем в тубу.
     * @param string $path
     * @return bool
     */
    private function isAllowedPayloadPath(string $path): bool
    {
        if ($path === '' || is_link($path) || !is_file($path)) {
            return false;
        }
        if (strpos(basename($path), 'temp-') !== 0) {
            return false;
        }
        return dirname($path) === self::spoolDir();
    }

    /**
     * Payload в tmp-файл (префикс "temp-" — для автоочистки cron через 5 минут).
     * tempnam даёт атомарное уникальное имя (md5(microtime) мог коллизировать при
     * конкуренции web/AGI/Dialer). Симлинк в downloadCacheDir не создаём: внутренние
     * IPC-payload не скачиваются через веб, а осиротевшие ссылки копились бы.
     * @param array $data
     * @return string путь к файлу или '' при отказе
     */
    public static function saveInTmpFile(array $data): string
    {
        try {
            $res_data = json_encode($data, JSON_THROW_ON_ERROR);
        } catch (Throwable $e) {
            return '';
        }
        return self::writeSpoolFile($res_data);
    }

    /**
     * Атомарно создаёт temp-файл в spool-каталоге и пишет в него содержимое.
     * @param string $content
     * @return string путь или '' при отказе
     */
    private static function writeSpoolFile(string $content): string
    {
        $tmpDir = self::spoolDir();
        if (!is_dir($tmpDir)) {
            // Создаётся только под root (mwMkdir); воркер создаёт каталог при старте.
            Util::mwMkdir($tmpDir, true);
        }
        // tempnam при недоступном каталоге молча берёт системный temp — такой файл
        // воркер не примет (isAllowedPayloadPath). Отказываем сразу, без ожидания таймаута.
        $filename = @tempnam($tmpDir, 'temp-');
        if ($filename === false) {
            return '';
        }
        if (dirname($filename) !== $tmpDir) {
            @unlink($filename);
            return '';
        }
        if (file_put_contents($filename, $content) === false) {
            unlink($filename);
            return '';
        }
        // Читатели — веб (www) и root-процессы.
        chown($filename, 'www');
        return $filename;
    }
}

if (isset($argv) && count($argv) !== 1
    && Util::getFilePathByClassName(ConnectorDB::class) === $argv[0]) {
    ConnectorDB::startWorker($argv ?? []);
}
