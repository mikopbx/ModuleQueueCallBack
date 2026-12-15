<?php
/*
 * MikoPBX - free phone system for small business
 * Copyright © 2017-2021 Alexey Portnov and Nikolay Beketov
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

use MikoPBX\Common\Models\CallQueueMembers;
use MikoPBX\Common\Models\CallQueues;
use MikoPBX\Common\Models\PbxSettings;
use MikoPBX\Core\Asterisk\AsteriskManager;
use MikoPBX\Core\System\BeanstalkClient;
use MikoPBX\Core\System\Util;
use MikoPBX\Core\Workers\WorkerCdr;
use Modules\ModuleQueueCallBack\bin\ConnectorDB;
use Modules\ModuleQueueCallBack\Lib\Logger;
use Throwable;

require_once 'Globals.php';

class Dialer
{
    private AsteriskManager $am;
    private string $peerNumber  = '';
    private int    $countCalls  = 5;
    private int    $callBillsec = 5;
    private int    $deltaHistory = 300;
    private int    $delayTime = 30;
    private string $queueID     = '';
    private bool   $badNumber   = false;
    private array  $queue;
    private const  QUEUE_LIST_FILE = '/tmp/queue-list-file.dmp';
    /**
     * Минимальное время жизни заявки (сек), считая от date_src_call.
     * delta_no_answered_calls — только окно поиска пропущенных в CDR; если использовать его
     * и как срок жизни, при окне ~100 с заявка истекает раньше, чем завершится повторный звонок клиента
     * или освободится агент.
     */
    private const  ORDER_TTL = 14400;
    /** AST_DEVICE_NOT_INUSE в событии QueueMember. */
    private const  MEMBER_STATUS_NOT_INUSE = '1';

    /**
     * Dialer constructor.
     */
    public function __construct()
    {
        $this->am         = Util::getAstManager('off');

        // module.db читает только ConnectorDB. Воркер недоступен — проход пропускаем
        // (записать результат всё равно нельзя).
        $response = ConnectorDB::invoke('getSettings', [], true, 10);
        if(empty($response['result'])){
            Util::sysLogMsg(__CLASS__, 'ConnectorDB unavailable, skip iteration');
            $this->badNumber = true;
            $this->queue = [];
            return;
        }
        $settings = $response['data'] ?? [];
        if(!empty($settings)){
            // Поля nullable: null/пустые значения не должны ломать типизированные свойства.
            $this->countCalls   = $this->intOrDefault($settings['count_calls'] ?? null, $this->countCalls);
            $this->callBillsec  = $this->intOrDefault($settings['call_billsec'] ?? null, $this->callBillsec, true);
            $this->peerNumber   = (string)($settings['peer_number'] ?? '');
            $this->delayTime    = $this->intOrDefault($settings['delay'] ?? null, $this->delayTime, true);
            $this->deltaHistory = $this->intOrDefault($settings['delta_no_answered_calls'] ?? null, $this->deltaHistory);
        }

        // Пустой peer_number: findFirst('') вернул бы первую очередь АТС,
        // и перезвон пошёл бы через очередь, которую никто не выбирал.
        $queueData = null;
        if($this->peerNumber !== ''){
            /** @var CallQueues $queueData */
            $queueData = CallQueues::findFirst([
                'id=:id:',
                'bind' => ['id' => $this->peerNumber],
            ]);
        }
        if($queueData){
            $this->queueID = (string)$queueData->uniqid;
            unset($queueData);
        }else{
            $this->badNumber = true;
        }

        $this->queue = [];
        if(file_exists(self::QUEUE_LIST_FILE)){
            try {
                $queue = json_decode(file_get_contents(self::QUEUE_LIST_FILE), true, 512, JSON_THROW_ON_ERROR);
                if(is_array($queue)){
                    $this->queue = $queue;
                }
            }catch (Throwable $e){
                Util::sysLogMsg(__CLASS__, 'Error parce file '.self::QUEUE_LIST_FILE);
            }
        }

    }

    /**
     * Приводит значение настройки к int; пустое или недопустимое значение заменяется на $default.
     * @param mixed $value
     * @param int   $default
     * @param bool  $allowZero
     * @return int
     */
    private function intOrDefault($value, int $default, bool $allowZero = false): int
    {
        if($value === null || $value === '' || !is_numeric($value)){
            return $default;
        }
        $value = (int)$value;
        if($value < 0 || (!$allowZero && $value === 0)){
            return $default;
        }
        return $value;
    }

    /**
     * Начало работы Dialer.
     */
    public function start():void{

        if($this->badNumber){
            return;
        }
        // Транзиентная ошибка (БД, AMI, Beanstalk) не должна ронять процесс:
        // непойманное исключение приводит к отключению модуля ядром (DisabledByException).
        try {
            $this->checkMissed();
            // Заявки приходят массивом: курсор БД не держится во время цикла
            // (раньше открытый resultset блокировал запись closeOrder в ConnectorDB).
            $response = ConnectorDB::invoke('getOpenOrders', [], true, 10);
            if(empty($response['result'])){
                Util::sysLogMsg(__CLASS__, 'getOpenOrders failed (ConnectorDB unavailable?)');
                return;
            }
            $callbackOrders = $response['data'] ?? [];

            foreach ($callbackOrders as $orderRow){
                $order = (object)$orderRow;
                $forUnSet = [];
                // Проверка кэша номеров на частое выполнение.
                foreach ($this->queue as $number => $dataJob){
                    $delta = time() - $dataJob;
                    if($delta > $this->delayTime){
                        $forUnSet[] = $number;
                    }
                }
                // Чистка старого кэш.
                foreach ($forUnSet as $number){
                    unset($this->queue[$number]);
                }
                // Анализ как давно был последний вызов на номер.
                if(isset($this->queue[$order->number])){
                    $delta = time() - $this->queue[$order->number];
                }else{
                    $delta = $this->delayTime + 1;
                    $this->queue[$order->number] = time();
                }
                if($delta > $this->delayTime){
                    try {
                        $this->invokeOrder($order);
                    }catch (Throwable $e){
                        Util::sysLogMsg(__CLASS__, 'invokeOrder failed: '.$e->getMessage());
                    }
                }
                sleep(2);
            }
        }catch (Throwable $e){
            Util::sysLogMsg(__CLASS__, 'Dialer iteration failed: '.$e->getMessage());
        }

        try {
            file_put_contents(self::QUEUE_LIST_FILE, json_encode($this->queue, JSON_THROW_ON_ERROR));
        }catch (Throwable $e){
            Util::sysLogMsg(__CLASS__, 'Error parce file '.self::QUEUE_LIST_FILE);
        }
    }

    /**
     * Проверка наличия пропущенных вызовов.
     */
    private function checkMissed():void{
        // sqlite3 /storage/usbdisk1/mikopbx/custom_modules/ModuleQueueCallBack/db/module.db 'select * from m_ModuleQueueCallBackOrder WHERE count_calls<>"-1"'
        // sqlite3 /storage/usbdisk1/mikopbx/astlogs/asterisk/cdr.db "select start,linkedid,src_num,dst_num,billsec from cdr_general where disposition<>'ANSWERED' AND start>'2021-03-09 16:50'";

        $extensionLength = PbxSettings::getValueByKey('PBXInternalExtensionLength');
        $time = date('Y-m-d H:i', time() - $this->deltaHistory);
        $missedCalls = [];

        $answeredCalls = [];

        $calls = $this->getTempCdr(["start>'$time'"], false);
        foreach ($calls as $call) {
            if($call['disposition'] === 'ANSWERED'){
                unset($missedCalls[$call['src_num']]);
                $answeredCalls[] = $call['linkedid'];
            }
            if(in_array($call['linkedid'], $answeredCalls, true)){
                continue;
            }
            if(!is_numeric($call['src_num']) || strlen($call['src_num']) <= $extensionLength){
                continue;
            }
            $missedCalls[$call['src_num']] = [
                'date_src_call' => $call['start'],
                'link_src_call' => $call['linkedid'],
            ];
        }
        unset($answeredCalls);

        $candidates = [];
        foreach ($missedCalls as $number => $data){
            $candidates[] = [
                'number'        => $number,
                'date_src_call' => $data['date_src_call'],
                'link_src_call' => $data['link_src_call'],
                'count_calls'   => $this->countCalls,
            ];
        }
        if(!empty($candidates)){
            // Запись и дедупликация (открытая заявка / обработанный link_src_call /
            // заявка в окне сканирования) — в ConnectorDB. $time — граница окна CDR.
            $result = ConnectorDB::invoke('createMissedOrders', [$candidates, $time], true, 10);
            if(empty($result['result'])){
                Util::sysLogMsg(__CLASS__, 'createMissedOrders failed (ConnectorDB unavailable?)');
            }
        }
    }

    /**
     * Проверка наличия свободного агента в очереди.
     * Свободный = не на паузе, не в разговоре, устройство в состоянии "Not in use".
     * @return bool
     */
    private function haveFreePeer():bool{
        if(empty($this->queueID)){
            return false;
        }
        $result  = $this->am->sendRequestTimeout('QueueStatus', ['Queue' => $this->queueID]);
        $members = $result['data']['QueueMember'] ?? null;
        if(is_array($members)){
            foreach ($members as $member){
                if(($member['Queue'] ?? $this->queueID) !== $this->queueID){
                    continue;
                }
                if(($member['Paused'] ?? '0') === '1' || ($member['InCall'] ?? '0') === '1'){
                    continue;
                }
                if(($member['Status'] ?? '') === self::MEMBER_STATUS_NOT_INUSE){
                    return true;
                }
            }
            return false;
        }

        // Fallback (AMI не вернул QueueMember): агент очереди хотя бы online.
        return $this->haveOnlineMember();
    }

    /**
     * Есть ли среди участников очереди зарегистрированный PJSIP-пир.
     * @return bool
     */
    private function haveOnlineMember():bool{
        $haveFree = false;
        $peers  = $this->am->getPjSipPeers();
        $availPeers = [];
        foreach ($peers as $peer){
            if($peer['state'] === 'OK'){
                $availPeers[] = $peer['id'];
            }
        }

        /** @var CallQueueMembers $member */
        $membersData = CallQueueMembers::find("queue='$this->queueID'");
        foreach ($membersData as $member){
            if(in_array($member->extension, $availPeers, true)){
                $haveFree = true;
                break;
            }
        }
        return $haveFree;
    }

    /**
     * Возвращает все завершенные временные CDR.
     * @param array $filter
     * @param bool  $fromTmpTable
     * @return array
     */
    public function getTempCdr(array $filter = [], bool $fromTmpTable = true):array
    {
        $filter['miko_result_in_file'] = true;
        if($fromTmpTable){
            $filter['miko_tmp_db'] = true;
        }
        $client = new BeanstalkClient(WorkerCdr::SELECT_CDR_TUBE);
        try {
            $result   = $client->request(json_encode($filter, JSON_THROW_ON_ERROR), 2);
            $filename = json_decode($result, true, 512, JSON_THROW_ON_ERROR);
        }catch (Throwable $e){
            $filename = '';
        }
        $result_data = [];
        if (file_exists($filename)) {
            try {
                $result_data = json_decode(file_get_contents($filename), true, 512, JSON_THROW_ON_ERROR);
            }catch (Throwable $e){
                Util::sysLogMsg('SELECT_CDR_TUBE', 'Error parse response.');
            }
            unlink($filename);
        }

        return $result_data;
    }

    /**
     * Варианты записи номера, встречающиеся в CDR: провайдер может передавать
     * входящий CallerID с «+» (04.12.2026: src_num=+375…), а набор идёт без него.
     * Точное сравнение строк без этих вариантов не видело активный разговор клиента.
     * @param string $number
     * @return array
     */
    public static function numberVariants(string $number):array
    {
        $digits = preg_replace('/\D/', '', $number);
        if($digits === ''){
            return [$number];
        }
        $variants = [$digits, '+'.$digits];
        if(strlen($digits) === 11 && ($digits[0] === '7' || $digits[0] === '8')){
            $tail = substr($digits, 1);
            $variants[] = '7'.$tail;
            $variants[] = '8'.$tail;
            $variants[] = '+7'.$tail;
        }
        return array_values(array_unique($variants));
    }

    /**
     * Выполнение задания на обзвон.
     * @param object $order строка m_ModuleQueueCallBackOrder (id, number, date_src_call, link_src_call, count_calls)
     */
    private function invokeOrder(object $order):void
    {
        // Номер для набора — как раньше (без ведущего «+»).
        $dst    = preg_replace("/^\D/", '', (string)$order->number);
        // Номера для поиска в CDR — все варианты записи.
        $arrDst = self::numberVariants((string)$order->number);

        if(!$this->isRelevant($order)){
            $this->closeOrder($order, -3);
            return;
        }

        $count_calls = $this->haveAnsweredCalls($order, $arrDst);
        if ($count_calls < 0) {
            $this->closeOrder($order, -1);
            return;
        }
        if($this->haveActiveCalls($order, $arrDst) || !$this->haveFreePeer() ){
            return;
        }
        // queueID гарантированно не пуст: иначе start() не выполняется (badNumber).
        $variable = "pt1c_cid=$dst,SRC_QUEUE=$this->queueID";
        $channel  = 'Local/' . $this->peerNumber . '@internal-originate-v2-queue';
        $context  = 'originate-wait';
        $this->am->Originate($channel, $dst, $context, 1, null, null, null, null, $variable, null, true);
    }

    /**
     * Закрытие заявки через ConnectorDB. При отказе заявка остаётся открытой —
     * следующий проход cron повторит попытку (closeOrder идемпотентен).
     * @param object $order
     * @param int    $status -1|-3
     */
    private function closeOrder(object $order, int $status):void
    {
        $result = ConnectorDB::invoke(
            'closeOrder',
            [(int)$order->id, $status, (string)$order->date_src_call],
            true,
            10
        );
        if(empty($result['result'])){
            Util::sysLogMsg(__CLASS__, 'closeOrder failed for order '.$order->id);
        }
    }

    /**
     * Не устарела ли заявка: живёт max(delta_no_answered_calls, ORDER_TTL) секунд.
     * Завершение по числу попыток/успешному разговору — в haveAnsweredCalls().
     * @param object $order
     * @return bool
     */
    private function isRelevant(object $order):bool{
        $d = \DateTime::createFromFormat('Y-m-d H:i:s.v', (string)$order->date_src_call);
        if ($d === false) {
            $d = \DateTime::createFromFormat('Y-m-d H:i:s', (string)$order->date_src_call);
        }
        if ($d === false) {
            return true;
        }
        $ttl = max($this->deltaHistory, self::ORDER_TTL);
        return (time() - $d->getTimestamp()) <= $ttl;
    }

    /**
     * Проверка, решена ли заявка. Возвращает -1, если:
     * - исходящий звонок клиенту длился дольше call_billsec;
     * - клиент сам дозвонился после пропущенного и разговор длился дольше call_billsec
     *   (04.12.2026: клиент перезвонил и проговорил 1:05, а модуль продолжал перезванивать);
     * - исчерпаны попытки.
     * @param object $order
     * @param array  $arrDst варианты номера клиента
     * @return int
     */
    private function haveAnsweredCalls(object $order, array $arrDst):int
    {
        $count_calls = (int)$order->count_calls;
        $outgoing = $this->getTempCdr([
            "start>:start: AND dst_num IN ({numbers:array})",
            'bind' => [
                'start'     => $order->date_src_call,
                'numbers'   => $arrDst
            ],
            'columns' => 'billsec,linkedid',
        ], false);
        // Одна попытка перезвона = один linkedid. Несколько строк CDR с одним linkedid
        // (резервные маршруты, неудачный транк) — это одна попытка, а не несколько.
        $attempts = [];
        foreach ($outgoing as $index => $call) {
            if ((int)($call['billsec'] ?? 0) > $this->callBillsec) {
                $count_calls = -1;
            }
            $linkedId = (string)($call['linkedid'] ?? '');
            $attempts[$linkedId !== '' ? $linkedId : "row-$index"] = true;
        }
        if (count($attempts) >= $this->countCalls) {
            // Слишком много попыток звонка.
            $count_calls = -1;
        }
        if ($count_calls < 0) {
            return $count_calls;
        }

        // Входящий от клиента после пропущенного, на который ответил сотрудник:
        // строки приложений (IVR, очередь, голосовая почта, воспроизведение) помечены
        // is_app=1 — их ответ разговором с клиентом не считается.
        $inbound = $this->getTempCdr([
            "start>:start: AND src_num IN ({numbers:array}) AND disposition=:disposition:"
            ." AND (is_app IS NULL OR is_app<>1) AND dst_chan<>''",
            'bind' => [
                'start'       => $order->date_src_call,
                'numbers'     => $arrDst,
                'disposition' => 'ANSWERED',
            ],
            'columns' => 'billsec,linkedid,src_chan',
        ], false);
        $sourceLinkedId = (string)($order->link_src_call ?? '');
        foreach ($inbound as $call) {
            $linkedId = (string)($call['linkedid'] ?? '');
            // Не считаем: собственные перезвоны модуля (их linkedid уже в исходящих,
            // плечи originate идут через internal-originate*) и исходный пропущенный звонок.
            if (isset($attempts[$linkedId]) || ($linkedId !== '' && $linkedId === $sourceLinkedId)) {
                continue;
            }
            if (strpos((string)($call['src_chan'] ?? ''), 'internal-originate') !== false) {
                continue;
            }
            if ((int)($call['billsec'] ?? 0) > $this->callBillsec) {
                (new Logger('Dialer'))->writeInfo([
                    'action'   => 'resolvedByInboundCall',
                    'order'    => $order->id,
                    'linkedid' => $linkedId,
                    'billsec'  => (int)$call['billsec'],
                ]);
                return -1;
            }
        }
        return $count_calls;
    }

    /**
     * Проверка наличия активных звонков (входящих от клиента или исходящих на него).
     * @param object $order
     * @param array  $arrDst варианты номера клиента
     * @return bool
     */
    private function haveActiveCalls(object $order, array $arrDst):bool
    {
        $result = false;
        $filter = [
            "start>:start: AND (src_num IN ({numbers:array}) OR dst_num IN ({numbers:array}))",
            'bind' => [
                'start'     => $order->date_src_call,
                'numbers'   => $arrDst
            ],
        ];
        $calls = $this->getTempCdr($filter);
        if (!empty($calls)) {
            unset($calls);
            // Есть текущие вызовы по этому номеру.
            $result = true;
        }
        return $result;
    }
}

$pidFile = '/var/run/callback-queue-dialer.pid';
if(file_exists($pidFile)){
    $pid     = file_get_contents($pidFile);
    $result  = shell_exec("/bin/ps -A -o pid | /bin/grep '^$pid\$' " );
    echo $result;
    if(!empty($result)){
        exit(1);
    }
}
$pid = getmypid();
file_put_contents($pidFile, $pid);

try {
    $dialer = new Dialer();
    $dialer->start();
}catch (Throwable $e){
    // Не даём исключению уйти наружу: ядро отключает модуль при DisabledByException.
    Util::sysLogMsg('Dialer', 'Fatal: '.$e->getMessage());
}



