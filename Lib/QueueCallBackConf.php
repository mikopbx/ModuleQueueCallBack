<?php
/**
 * Copyright © MIKO LLC - All Rights Reserved
 * Unauthorized copying of this file, via any medium is strictly prohibited
 * Proprietary and confidential
 * Written by Alexey Portnov, 12 2019
 */

namespace Modules\ModuleQueueCallBack\Lib;
use MikoPBX\Common\Models\CallQueues;
use MikoPBX\Common\Models\CustomFiles;
use MikoPBX\Common\Models\SoundFiles;
use MikoPBX\Core\System\PBX;
use MikoPBX\Core\System\Util;
use MikoPBX\Core\Workers\Cron\WorkerSafeScriptsCore;
use MikoPBX\Modules\Config\ConfigClass;
use MikoPBX\Modules\PbxExtensionUtils;
use Modules\ModuleQueueCallBack\bin\ConnectorDB;
use Modules\ModuleQueueCallBack\Models\ModuleQueueCallBack;
use Modules\ModuleQueueCallBack\Models\ModuleQueueList;

class QueueCallBackConf extends ConfigClass
{
    public const QUEUE_CONTEXT = 'queue-callback-order';

    /**
     * Receive information about mikopbx main database changes
     *
     * @param mixed $data
     */
    public function modelsEventChangeData($data): void
    {
        if ( $data['model'] === ModuleQueueList::class) {
            $moduleEnabled  = PbxExtensionUtils::isEnabled($this->moduleUniqueId);
            $this->generateCustomConfig($moduleEnabled);
            PBX::dialplanReload();
        }
    }

    /**
     * Настройки модуля. Чтение module.db — через ConnectorDB; прямое короткое чтение
     * только если воркер не запущен (диалплан на загрузке, включение модуля).
     * @return array
     */
    private function readSettings(): array
    {
        $data = ConnectorDB::readForHook('getSettings', function () {
            $setting = ModuleQueueCallBack::findFirst();
            return $setting ? $setting->toArray() : [];
        });
        return $data ?? [];
    }

    /**
     * id очередей с callback-меню (m_CallQueues.id). Источник — как в readSettings().
     * @return array|null null — список недоступен (воркер занят, кэша нет)
     */
    private function readQueueIds(): ?array
    {
        // Без кэша и с увеличенным ожиданием: устаревший список очередей молча
        // оставил бы queues.conf без callback-меню для только что добавленной очереди.
        $rows = ConnectorDB::readForHook('getQueueList', function () {
            return ModuleQueueList::find()->toArray();
        }, false, 15);
        return $rows === null ? null : array_column($rows, 'idQueue');
    }

    private function getPlabackString(array $setting, $name):string
    {
        $playbackConf = '';
        $filename = '';
        if(!empty($setting[$name])){
            $filename = $this->getSoundFileByID($setting[$name]);
        }
        if(file_exists($filename.'.wav')){
            $playbackConf = "same => n,Playback($filename)".PHP_EOL."\t";
        }
        return $playbackConf;
    }

    /**
     * Генерация дополнительных контекстов.
     *
     * @return string
     */
    public function extensionGenContexts():string
    {
        $setting      = $this->readSettings();
        $playbackConf = $this->getPlabackString($setting, "alert_for_user");
        $playbackOk   = $this->getPlabackString($setting, "annonce_order_ok");

        $conf = "[".self::QUEUE_CONTEXT."]".PHP_EOL.
                "exten => 1,1,Agi({$this->moduleDir}/agi-bin/CallbackRegistrar.php)".PHP_EOL."\t".
                $playbackOk.
                "same => n,Hangup()".PHP_EOL.PHP_EOL;

        $conf.= '[internal-originate-v2-queue]'.PHP_EOL.
                'exten => _X!,1,Set(MASTER_CHANNEL(ORIGINATE_DST_EXTEN)=${pt1c_cid})'.PHP_EOL."\t".
                'same => n,Set(_NOCDR=1)'.PHP_EOL."\t".
                'same => n,ExecIf($["${pt1c_cid}x" != "x"]?Set(CALLERID(num)=${pt1c_cid}))'.PHP_EOL."\t".
                'same => n,GosubIf($["${DIALPLAN_EXISTS(${CONTEXT}-custom,${EXTEN},1)}" == "1"]?${CONTEXT}-custom,${EXTEN},1)'.PHP_EOL."\t".
                // Формат Asterisk 21+ (без слота macro):
                // Queue(name,options,URL,announce,timeout,AGI,gosub,rule,position).
                'same => n,ExecIf($["${SRC_QUEUE}x" != "x"]?Queue(${SRC_QUEUE},kT,,,300,,originate-answer))'.PHP_EOL.PHP_EOL.

                '[originate-answer]'.PHP_EOL.
                'exten => s,1,Set(IS_ORGNT=${EMPTY})'.PHP_EOL."\t".
                'same => n,Set(orign_chan=${CHANNEL})'.PHP_EOL."\t".
                'same => n,ExecIf($[ "${CHANNEL:0:5}" == "Local" ]?Set(pl=${IF($["${CHANNEL:-1}" == "1"]?2:1)}))'.PHP_EOL."\t".
                'same => n,ExecIf($[ "${CHANNEL:0:5}" == "Local" ]?Set(orign_chan=${IMPORT(${CUT(CHANNEL,\;,1)}\;${pl},DIALEDPEERNAME)}))'.PHP_EOL."\t".
                'same => n,Set(MASTER_CHANNEL(ORIGINATE_SRC_CHANNEL)=${orign_chan})'.PHP_EOL."\t".
                $playbackConf.
                'same => n,return'.PHP_EOL.PHP_EOL.

                '[originate-wait]'.PHP_EOL.
                'exten => failed,1,Hangup()'.PHP_EOL.
                    'exten => _[0-9*#+a-zA-Z][0-9*#+a-zA-Z]!,1,ExecIf($[ "${EXTEN}" != "h" ]?ChannelRedirect(${ORIGINATE_SRC_CHANNEL},all_peers,${ORIGINATE_DST_EXTEN},1))'.PHP_EOL."\t".
                    'same => n,Hangup()'.PHP_EOL;

        return $conf;
    }

    /**
     * Генератор modules.conf
     *
     * @return string
     */
    public function generateModulesConf(): string
    {
        return 'load => app_channelredirect.so'.PHP_EOL;
    }

    /**
     * Добавление задач в crond.
     *
     * @param array $tasks
     */
    public function createCronTasks(array &$tasks): void
    {
        if ( ! is_array($tasks)) {
            return;
        }
        $workerPath   = "{$this->moduleDir}/bin/Dialer.php";
        $phpPath      = Util::which('php');
        $tasks[]      = "*/1 * * * * {$phpPath} -f {$workerPath} > /dev/null 2> /dev/null\n";
    }

    /**
     * Воркеры модуля для WorkerSafeScriptsCore.
     * ConnectorDB — единственная точка записи в module.db (Beanstalk IPC).
     * @return array
     */
    public function getModuleWorkers(): array
    {
        return [
            [
                'type'   => WorkerSafeScriptsCore::CHECK_BY_BEANSTALK,
                'worker' => ConnectorDB::class,
            ],
        ];
    }

    /**
     * Process some actions after module enable
     *
     * @return void
     */
    public function onAfterModuleEnable(): void
    {
        $this->generateCustomConfig();
        PBX::dialplanReload();
    }

    /**
     * Process module disable request
     *
     * @return bool
     */
    public function onBeforeModuleDisable(): bool
    {
        $this->generateCustomConfig(false);
        PBX::dialplanReload();
        return true;
    }

    /**
     * Правка файла queues.conf
     */
    public function generateCustomConfig($enable = true):void
    {
        $files = $this->getCustomQueueConf();
        if(!$files){
            return;
        }
        $queueIds = $this->readQueueIds();
        if($queueIds === null){
            // Список очередей недоступен — queues.conf не трогаем, чтобы не потерять секции.
            return;
        }
        $data = base64_decode($files->content);
        $parser = new ParserIni('; ModuleQueueCallBack');
        $parser->parse($data);
        foreach ($queueIds as $idQueue){
            /** @var CallQueues $q */
            $q = CallQueues::findFirst($idQueue);
            if(!$q){
                continue;
            }
            if($enable){
                $parser->set($q->uniqid, 'queue-thankyou', '', '', '=', '+');
                $parser->set($q->uniqid, 'context', self::QUEUE_CONTEXT, '', '=', '+');
            }else{
                $parser->unSet($q->uniqid, '+');
            }
            unset($q);
        }
        $files->mode    = 'append';
        $files->content = base64_encode($parser->getResult());
        // Без changed='1' ядро (WorkerModelsEvents) не перегенерирует queues.conf.
        $files->changed = '1';
        $files->save();
    }

    /**
     * Запись m_CustomFiles для queues.conf; null, если её нет
     * (Phalcon 5 возвращает null, Phalcon 4 — false).
     * @return CustomFiles|null
     */
    private function getCustomQueueConf(): ?CustomFiles
    {
        $filename = $this->config->path('asterisk.astetcdir').'/queues.conf';
        $filter = [
            "filepath=:filepath:",
            'bind' => [
                'filepath'  => $filename
            ]
        ];
        /** @var CustomFiles|null|false $files */
        $files = CustomFiles::findFirst($filter);
        return $files ?: null;
    }

    /**
     * Возвращает путь к аудио файлу.
     * @param $sound_file_id
     * @return string
     */
    public function getSoundFileByID($sound_file_id):string{
        $filename = '';
        /** @var SoundFiles $fileData */
        // Значение приходит из настроек (POST админки) — только через bind.
        $fileData = SoundFiles::findFirst([
            'id=:id:',
            'bind' => ['id' => (int)$sound_file_id],
        ]);
        if($fileData){
            $filename = Util::trimExtensionForFile($fileData->path);
        }
        return $filename;
    }
}