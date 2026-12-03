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
 * Единственная точка записи в module.db (образец — ModuleAutoDialer/bin/ConnectorDB.php).
 * Dialer (cron), CallbackRegistrar (AGI) и контроллер админки пишут через invoke(),
 * воркер сериализует запись — исключает конкуренцию за SQLite между процессами
 * (PDOException "database is locked", отключавший модуль 30.11.2026).
 */
class ConnectorDB extends WorkerBase
{
    private const SAVE_RETRIES       = 5;
    private const SAVE_RETRY_PAUSE_US = 300000;

    private const ALLOWED_IPC_METHODS = [
        'createMissedOrders', 'closeOrder', 'registerIvrOrder',
        'saveSettings', 'saveQueueListRow', 'deleteRow', 'changePriority',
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
        $beanstalk = new BeanstalkClient(self::class);
        $beanstalk->subscribe(self::class, [$this, 'onEvents']);
        $beanstalk->subscribe($this->makePingTubeName(self::class), [$this, 'pingCallBack']);
        while ($this->needRestart === false) {
            $beanstalk->wait();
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
            $tube->reply(serialize($res_data));
        }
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
                $this->logger->writeError(['action' => __FUNCTION__, 'number' => $number]);
            }
        }
        $res->success = true;
        $res->data = ['created' => $created, 'skipped' => $skipped];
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
                $result = $client->request($pathToData, $timeout);
                if (!is_string($result) || $result === '') {
                    return [];
                }
                $object = unserialize($result, ['allowed_classes' => [PBXApiResult::class]]);
                return is_array($object) ? $object : [];
            }
            $pathToData = self::saveInTmpFile($req);
            $client->publish($pathToData);
            return true;
        } catch (Throwable $e) {
            Util::sysLogMsg('ConnectorDB', 'invoke ' . $function . ' failed: ' . $e->getMessage());
            return $retVal ? [] : false;
        }
    }

    /**
     * Каталог spool-файлов IPC (core.tempDir/ModuleQueueCallBack, fallback /tmp).
     * @return string
     */
    private static function spoolDir(): string
    {
        $di = MikoPBXVersion::getDefaultDi();
        if ($di) {
            $tempDir = $di->getShared('config')->path('core.tempDir');
            if (!empty($tempDir)) {
                return $tempDir . '/ModuleQueueCallBack';
            }
        }
        return '/tmp';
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
        $dir = dirname($path);
        return $dir === self::spoolDir() || $dir === '/tmp';
    }

    /**
     * Payload в tmp-файл (префикс "temp-" — для автоочистки cron через 5 минут).
     * @param array $data
     * @return string
     */
    public static function saveInTmpFile(array $data): string
    {
        try {
            $res_data = json_encode($data, JSON_THROW_ON_ERROR);
        } catch (Throwable $e) {
            return '';
        }
        $tmpDir = '/tmp';
        $downloadCacheDir = '';
        $di = MikoPBXVersion::getDefaultDi();
        if ($di) {
            $dirsConfig = $di->getShared('config');
            $tmoDirName = $dirsConfig->path('core.tempDir') . '/ModuleQueueCallBack';
            Util::mwMkdir($tmoDirName);
            chown($tmoDirName, 'www');
            if (file_exists($tmoDirName)) {
                $tmpDir = $tmoDirName;
            }
            $downloadCacheDir = $dirsConfig->path('www.downloadCacheDir');
            if (!file_exists($downloadCacheDir)) {
                $downloadCacheDir = '';
            }
        }
        $fileBaseName = md5(microtime(true));
        $filename = $tmpDir . '/temp-' . $fileBaseName;
        file_put_contents($filename, $res_data);
        if (!empty($downloadCacheDir)) {
            $linkName = $downloadCacheDir . '/' . $fileBaseName;
            Util::createUpdateSymlink($filename, $linkName, true);
        }
        chown($filename, 'www');
        return $filename;
    }
}

if (isset($argv) && count($argv) !== 1
    && Util::getFilePathByClassName(ConnectorDB::class) === $argv[0]) {
    ConnectorDB::startWorker($argv ?? []);
}
