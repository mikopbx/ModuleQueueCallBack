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

namespace Modules\ModuleQueueCallBack\Lib;

use MikoPBX\Core\System\System;
use MikoPBX\Core\System\Util;

/**
 * Простой файловый логгер без composer-зависимостей (в отличие от Lib/Logger
 * в ModuleAutoDialer, который требует cesargb/log-rotation).
 * Ротация по размеру при каждой записи; ошибки дублируются в syslog.
 */
class Logger
{
    private const MAX_SIZE  = 1048576; // 1 МБ
    private const MAX_FILES = 3;

    private string $logFile;

    /**
     * Logger constructor.
     * @param string $name имя файла лога (без расширения)
     */
    public function __construct(string $name)
    {
        $logPath = System::getLogDir() . '/ModuleQueueCallBack/';
        if (!is_dir($logPath)) {
            Util::mwMkdir($logPath);
            Util::addRegularWWWRights($logPath);
        }
        $this->logFile = $logPath . $name . '.log';
    }

    /**
     * @param mixed $data строка или массив/объект для JSON-кодирования
     */
    public function writeInfo($data): void
    {
        $this->write('info', $data);
    }

    /**
     * @param mixed $data
     */
    public function writeError($data): void
    {
        $this->write('error', $data);
    }

    /**
     * @param string $level
     * @param mixed  $data
     */
    private function write(string $level, $data): void
    {
        if (is_string($data)) {
            $message = $data;
        } else {
            $message = json_encode($data, JSON_UNESCAPED_UNICODE);
            if (!is_string($message)) {
                $message = '';
            }
        }
        $this->rotate();
        $line = '[' . date('Y-m-d H:i:s') . '][' . $level . '] ' . $message . PHP_EOL;
        @file_put_contents($this->logFile, $line, FILE_APPEND | LOCK_EX);
        if ($level === 'error') {
            Util::sysLogMsg('ModuleQueueCallBack', $message);
        }
    }

    /**
     * Сдвиг архивов: current -> .1 -> .2 -> .3, самый старый удаляется.
     */
    private function rotate(): void
    {
        clearstatcache(true, $this->logFile);
        if (!file_exists($this->logFile) || filesize($this->logFile) < self::MAX_SIZE) {
            return;
        }
        for ($i = self::MAX_FILES - 1; $i >= 1; $i--) {
            $from = $this->logFile . '.' . $i;
            if (file_exists($from)) {
                @rename($from, $this->logFile . '.' . ($i + 1));
            }
        }
        @rename($this->logFile, $this->logFile . '.1');
    }
}
