# CLAUDE.md

Модуль расширения MikoPBX: обратный звонок клиентам, не дождавшимся ответа в очереди
(и заказавшим callback из очереди). Namespace `Modules\ModuleQueueCallBack\`.

## CRITICAL RULES

- `git commit` / `git push` — только по явной просьбе пользователя. Рабочая ветка — `develop`.
- Не изменять файлы вне директории модуля на PBX (`/usr/www/src/`, `/offload/`, `/etc/` и т.д.).
- Не удалять директорию модуля на сервере целиком — в `db/module.db` лежат настройки и заявки.
- Не включать модуль и не запускать `bin/Dialer.php` на сервере без согласования: воркер делает
  реальные Originate-вызовы на номера из CDR (внешние клиенты).
- Устанавливать модуль целиком — только через `WorkerModuleInstaller` (см. ниже). Ручная распаковка zip
  в `custom_modules/` ломает регистрацию/права (на boffart уже лежит мусор `__MACOSX/`, `.DS_Store` —
  следы такой распаковки).

## Окружение

| Что | Где |
|---|---|
| Исходники Core (develop) | `/Volumes/DevDisk/apor/Developement/MikoPBX/mikopbx/Core` |
| Правила фреймворка модулей в Core | `Core/src/Modules/AGENTS.md` — читать перед правкой хуков/Setup |
| Прочие модули (образцы) | `/Volumes/DevDisk/apor/Developement/MikoPBX/Extensions/*` (у большинства есть свой CLAUDE.md) |
| Тестовый PBX | `ssh serber@boffart.miko.ru` (на 2026-11-11: MikoPBX 2026.6.86-dev, PHP 8.4, Phalcon 5.23) |
| Модуль на PBX | `/storage/usbdisk1/mikopbx/custom_modules/ModuleQueueCallBack/` |
| БД модуля | `.../ModuleQueueCallBack/db/module.db` (таблицы `m_ModuleQueueCallBack`, `m_ModuleQueueList`, `m_ModuleQueueCallBackOrder`) |
| Главная БД PBX | `/cf/conf/mikopbx.db` (`m_PbxExtensionModules`, `m_CallQueues`, `m_CustomFiles`) |
| Логи | `/storage/usbdisk1/mikopbx/log/system/messages`, `.../log/php/php-error.log`, `.../log/ModuleQueueCallBack/` |

`sqlite3` в однострочниках через ssh: строковые литералы только в одинарных кавычках
(`where uniqid='ModuleQueueCallBack'`), двойные кавычки SQLite трактует как идентификатор.

## Общие правила модулей MikoPBX

### Соглашения, на которые опирается ядро (не проверяются явно)
- UniqueID начинается с `Module`; конфиг-класс ищется по имени `Lib\<UniqueID без "Module">Conf`
  (здесь `Lib\QueueCallBackConf`). Неверное имя → модуль молча считается «без конфиг-класса».
- Namespace классов — ровно 3 сегмента `Modules\<UniqueID>\<Dir>`; иначе `ModulesModelsBase`/`ConfigClass`
  теряют привязку к БД модуля и `moduleUniqueId`.
- Хуки — строковые константы из `Core/src/Modules/Config/*Interface.php` и `Core/Asterisk/Configs/AsteriskConfigInterface.php`
  (`extensionGenContexts`, `generateModulesConf` и т.д. живут в `AsteriskConfigClass`, от которого наследуется `ConfigClass`).
  Исключения в хуках проглатываются и пишутся в syslog. Несовместимая сигнатура override — fatal; ядро при старте
  прогоняет каждый включённый модуль в отдельном `php -r` и принудительно отключает упавшие.
- `onBeforeModuleEnable/Disable` выполняются в транзакции-пробе, которая всегда откатывается — ничего там не сохранять.
- Схема БД модуля создаётся из аннотаций моделей (`@Column`, `@Indexes`) в `PbxExtensionSetup::installDB()`;
  отдельных миграций нет. Новое поле = новая аннотация + переустановка/обновление модуля.

### Скрипты bin/ и agi-bin/
- Начинаются с `require_once 'Globals.php';`. Симлинк не нужен: `/usr/www/src/Core/Config` есть в
  `include_path` PHP на PBX (проверено на boffart).
- Cron-задачи регистрируются через хук `createCronTasks()`; PID-файл для защиты от параллельного запуска — в `/var/run/`.

### Совместимость
- `min_pbx_version` в `module.json` — 2020.2.757, поэтому код должен работать на PHP 7.4 и 8.x, Phalcon 4 и 5:
  без `match`, union types, named args, constructor promotion, `?->`, `str_contains()/str_starts_with()`.
- Различия Phalcon 4/5 (DI, Validation, Uniqueness, Text, Logger) — через `Lib/MikoPBXVersion.php`.
- Устаревшие, но рабочие в 2026.6 API: `PBX::dialplanReload()` (→ `ExtensionsConf::reload()`),
  `Util::sysLogMsg()` (→ `SystemMessages::sysLogMsg()`). Заменять только с проверкой на старых версиях.
- Перед использованием API ядра проверять его наличие в `Core/src` (develop) — и учитывать, что на старых PBX его может не быть.

### Установка на тестовый PBX
**zip класть только в отдельный временный каталог.** При ошибке установки `WorkerModuleInstaller::cleanupAfterFailure()`
делает `rm -rf` каталога модуля **и** `dirname(filePath)`. Zip в `/home/serber/` (как в CLAUDE.md некоторых модулей)
при неудаче удалит весь домашний каталог. Бэкап `db/module.db` хранить вне этого временного каталога.
```bash
# из корня модуля
rm -f ../ModuleQueueCallBack.zip
COPYFILE_DISABLE=1 zip -qr ../ModuleQueueCallBack.zip . -x "*.git*" -x "*.DS_Store" -x "*__MACOSX*" -x "CLAUDE.md"
ssh serber@boffart.miko.ru 'M=/storage/usbdisk1/mikopbx/custom_modules/ModuleQueueCallBack;
  cp $M/db/module.db /home/serber/ModuleQueueCallBack.module.db.bak-$(date +%Y%m%d%H%M);
  rm -rf /tmp/qcb-install && mkdir /tmp/qcb-install;
  redis-cli -n 2 FLUSHDB'   # сброс кэша метаданных моделей, см. ниже
scp ../ModuleQueueCallBack.zip serber@boffart.miko.ru:/tmp/qcb-install/
ssh serber@boffart.miko.ru 'cat > /tmp/qcb-install/settings.json <<EOF
{"currentModuleDir":"/storage/usbdisk1/mikopbx/custom_modules/ModuleQueueCallBack",
 "filePath":"/tmp/qcb-install/ModuleQueueCallBack.zip","uniqid":"ModuleQueueCallBack"}
EOF
php -f /usr/www/src/PBXCoreREST/Workers/WorkerModuleInstaller.php start /tmp/qcb-install/settings.json;
cat /tmp/qcb-install/installation_progress /tmp/qcb-install/installation_error'
```
Успех: `installation_progress`=100 и пустой `installation_error`. Состояние enabled/disabled установка не меняет.

Метаданные моделей кэшируются в Redis DB#2 (`_PH_METADATA:*`, TTL 600 с). Без `FLUSHDB` повторная установка
в течение этого окна молча не применяет новые `@Column` (проверено 2026-11-11). После установки проверять
`sqlite3 .../db/module.db "pragma table_info(<таблица>)"`.

Точечная отладочная правка одного файла: `scp <file> serber@boffart.miko.ru:/storage/usbdisk1/mikopbx/custom_modules/ModuleQueueCallBack/<file>`
(затем `php -l` на сервере). Итоговая проверка — всё равно установкой zip.

### Кэши (после изменения Messages/*.php, Volt-шаблонов, PHP)
```bash
ssh serber@boffart.miko.ru 'redis-cli -n 4 FLUSHDB && rm -rf /var/tmp/www_cache/volt/* && php -r "opcache_reset();" 2>/dev/null'
```
Redis DB#4 — переводы (`LocalisationArray:*`), `/var/tmp/www_cache/volt/` — скомпилированные шаблоны.

### JavaScript
Редактировать только `public/assets/js/src/*.js`; `public/assets/js/*.js` + `.map` — результат Babel:
```bash
cd /Users/apor/Developement/MikoPBX/MikoPBXUtils && cp babel.config.json babel.config.json.bak && \
echo '{"presets":[["@babel/preset-env",{"targets":{"chrome":50,"ie":11,"firefox":45}}]]}' > babel.config.json && \
./node_modules/.bin/babel /Volumes/DevDisk/apor/Developement/MikoPBX/Extensions/ModuleQueueCallBack/public/assets/js/src/module-queue-call-back-index.js \
  --out-dir /Volumes/DevDisk/apor/Developement/MikoPBX/Extensions/ModuleQueueCallBack/public/assets/js/ --source-maps; \
mv babel.config.json.bak babel.config.json
```

### Переводы
`Messages/*.php` (26+ языков). Вручную правится `ru.php` (и при необходимости `en.php`); остальные языки приходят
через Weblate (коммиты «Translated using Weblate») — не перетирать их массово.

### CI
`.github/workflows/build.yml` → reusable `mikopbx/.github-workflows/.../extension-publish.yml@master` на push в
`master`/`develop`. Версия (`%ModuleVersion%`) и релиз формируются CI, `module.json` → `release_settings`.

## Архитектура модуля

| Файл | Роль |
|---|---|
| `Lib/QueueCallBackConf.php` | Хуки: контексты диалплана, `load => app_channelredirect.so`, cron `*/1` для `bin/Dialer.php`, правка `queues.conf` при enable/disable и при изменении `ModuleQueueList` |
| `Lib/ParserIni.php` | Правка `queues.conf` через `m_CustomFiles` (mode `append`, секции `[QUEUE-uniqid](+)` с маркером `; ModuleQueueCallBack`) |
| `agi-bin/CallbackRegistrar.php` | Контекст `queue-callback-order`: клиент в очереди нажал `1` → создаётся/обновляется заявка |
| `bin/Dialer.php` | Cron-воркер: собирает пропущенные из CDR (через Beanstalk `WorkerCdr::SELECT_CDR_TUBE`), при наличии online-агента очереди делает Originate `Local/<id>@internal-originate-v2-queue` → `Queue()` → `ChannelRedirect` на номер клиента |
| `App/` | Настройки в админке: очередь для перезвона (`peer_number` = `m_CallQueues.id`), число попыток, мин. billsec, окно анализа, задержка, звуки; список очередей с callback-меню (`ModuleQueueList.idQueue` = `m_CallQueues.id`) |

Статусы `ModuleQueueCallBackOrder.count_calls`: `>0` — осталось попыток; `-1` — дозвонились (billsec > `call_billsec`)
или исчерпаны попытки; `-3` — заявка устарела (старше `delta_no_answered_calls`).

Контексты модуля (`internal-originate-v2*`, `originate-answer`, `originate-create-chan`, `originate-wait`) не пересекаются
с ядром 2026.6 (там `originate-answer-channel`/`originate-create-channel`).

## Исправлено (2026-11-11, проверено на PBX 2026.6.86-dev)

- Срок жизни заявки: `delta_no_answered_calls` — только окно поиска пропущенных в CDR; заявка живёт
  `max(delta_no_answered_calls, Dialer::ORDER_TTL)` (4 ч) от `date_src_call`. Раньше при окне 100 с заявка уходила в `-3`
  до первой попытки (тест 2026-11-11: клиент перезвонил и висел в очереди → `haveActiveCalls`, затем истечение).
  `ModuleQueueCallBackOrder.source` (`ivr`/`missed`, NULL у старых записей) — источник заявки, для диагностики.
- `generateCustomConfig()` ставит `m_CustomFiles.changed='1'`: в 2026.6 `WorkerModelsEvents` применяет custom-файл
  (`ApplyCustomFilesAction` + `ReloadQueuesAction`) только при этом флаге; без него `context=queue-callback-order`
  не попадал в `/etc/asterisk/queues.conf` и меню «нажмите 1» не работало.
- Списки звуковых файлов: Phalcon 5 `Select` экранирует текст option, поэтому HTML иконки из `getRepresent()`
  показывался как текст. Контроллер отдаёт текст без тегов, иконку добавляет `initSoundDropdowns()` в JS
  (класс `sound-select` у select). Имена файлов в HTML не вставляются.
- `[internal-originate-v2-queue]`: `Queue()` в формате Asterisk 21+ (без слота `macro`, gosub `originate-answer` — 7-й аргумент).
  Старый формат `,,,originate-answer` в 22.x попадал в `rule` → gosub не вызывался, `ORIGINATE_SRC_CHANNEL` пуст,
  `ChannelRedirect requires an argument`, обрыв после ответа клиента. Ветвление по `VERSION()` невозможно:
  `func_version.so` в MikoPBX не загружен. На PBX с Asterisk < 21 gosub попадёт в слот `macro` — там модуль не работает.
  Перезвон не пишет CDR (`_NOCDR=1`) — диагностика по `/storage/usbdisk1/mikopbx/log/asterisk/{messages,verbose}`.
- `haveAnsweredCalls()`: попытки считаются по уникальным `linkedid`, а не по строкам CDR. Один перезвон с резервным
  маршрутом (упавший транк + рабочий) даёт 2 строки CDR и раньше съедал 2 попытки — заявка закрывалась `-1`
  без успешного разговора. Успех по-прежнему `billsec > call_billsec` (строго больше).
- `CallbackRegistrar.php`, `saveTableDataAction()` — PHQL через bind.
- `getCustomQueueConf()` возвращает `?CustomFiles` (null/false из `findFirst()` больше не дают TypeError).
- `haveFreePeer()` — AMI `QueueStatus` по очереди: свободен участник со `Status=1` (Not in use), `Paused=0`, `InCall=0`.
  Если AMI не вернул `QueueMember` — fallback на старую проверку «участник online» через `getPjSipPeers()`.
- Удалена недостижимая ветка без очереди и её контексты `[internal-originate-v2]`, `[originate-create-chan]`
  (в других модулях не используются).
- Настройки в `Dialer` приводятся через `intOrDefault()`; null/пустые/отрицательные значения → значения по умолчанию.
