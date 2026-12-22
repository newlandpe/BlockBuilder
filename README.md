# BlockBuilder

[![Build](https://github.com/newlandpe/BlockBuilder/actions/workflows/build.yml/badge.svg)](https://github.com/newlandpe/BlockBuilder/actions/workflows/build.yml)

Плагін для Axolotl-PM (API 5), який будує споруди з JSON. Перевірено на Axolotl-PM 5.53.0.

## Встановлення
Покладіть `BlockBuilder.phar` у `plugins/`, запустіть сервер, а JSON-файли покладіть у
`plugin_data/BlockBuilder/builds/`. PHAR збирає GitHub Actions
(`newlandpe/pmmp-phar-action`), релізи публікуються за тегами `v*`.

## Команди (лише OP)
| Команда | Дія |
|---|---|
| `/bb list` | список файлів |
| `/bb check <файл>` | перевірити без будівництва |
| `/bb build <файл> [x y z [світ]]` | побудувати (без координат береться `origin`) |
| `/bb here <файл>` | `origin` = блок під ногами гравця |
| `/bb cancel` | зупинити |
| `/bb undo` | скасувати останнє будівництво |

`undo` зберігається в пам'яті до перезапуску; вміст контейнерів не відновлюється.

## Контракт JSON
    { "origin": [0, 64, 0], "ops": [ ... ] }

`origin` необов'язковий (типово `[0, 64, 0]`). Координати в операціях відносні до нього, цілі.
Операції виконуються по порядку, пізніші перезаписують попередні. `air` очищує.

| op | поля | результат |
|---|---|---|
| `box` | `b`, `from`, `to` | заповнений паралелепіпед, межі включно |
| `walls` | `b`, `from`, `to` | чотири бічні стіни |
| `set` | `b`, `at: [[x,y,z], ...]` | окремі блоки |
| `gable` | `b`, `from`, `to`, `axis` | фронтон: кожен шар вужчий на 1 з обох боків |
| `roof` | `b` (гребінь), `stairs`, `from`, `to`, `axis` | двосхилий дах |

`axis` (`x` або `z`, типово `z`) - напрямок гребеня даху.

### meta (необов'язковий об'єкт)
| ключ | значення |
|---|---|
| `facing` | north, south, east, west, up, down |
| `half` | двері: lower, upper; сходи й люки: bottom, top |
| `open` | true, false |
| `type` | плити: bottom, top, double |
| `axis` | колоди: x, y, z |
| `hanging` | ліхтарі: true, false |
| `persistent` | листя: true, false |
| `text` | таблички: до 4 рядків |

Назви блоків - ті, що розуміє сервер (як у `/give`), з префіксом `minecraft:` або без.
Додаткові заміни задаються в `config.yml` → `aliases`. Невідомий блок чи хибне значення
зупиняє будівництво ще до першої зміни світу; непідтримуваний ключ meta дає попередження.
