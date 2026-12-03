#!/usr/bin/php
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

use MikoPBX\Core\Asterisk\AGI;
use MikoPBX\Core\System\Util;
use Modules\ModuleQueueCallBack\bin\ConnectorDB;

require_once 'Globals.php';

$agi      = new AGI();
$number   = (string)$agi->request['agi_callerid'];
$linkedid = (string)$agi->get_variable('CHANNEL(linkedid)', true);

// Запись — только через ConnectorDB (единый писатель module.db).
// AGI синхронный: короткий таймаут, несколько попыток; при отказе не ронять вызов.
$result = [];
for ($i = 0; $i < 3; $i++) {
    $result = ConnectorDB::invoke('registerIvrOrder', [$number, $linkedid], true, 5);
    if (!empty($result['result'])) {
        break;
    }
}
if (empty($result['result'])) {
    Util::sysLogMsg('CallbackRegistrar', 'Failed to register callback order for '.$number);
}

$agi->set_variable('MASTER_CHANNEL(M_DIALSTATUS)', 'ANSWER');
