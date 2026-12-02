# Testing
PO screenshot (02.12.2026) confirms the previous Docker setup serves the WordPress language installer on localhost:8080. It does not confirm completed installation or persistence.

Current changes: plugin activation/schema, basic auth and profile/catalog code. Runtime tests pending. Run PHP lint on plugin source, then activate on a disposable installed WordPress site and verify five tables, repeated activation, roles, pages and registrations. Test mail via http://localhost:8025 (local Mailpit). Do not use real accounts/data. Financial and booking tests are not implemented yet.

## 02.12.2026 — установка

PO предоставил скриншот рабочей русскоязычной панели WordPress (версия 7.1.5 на скриншоте), сайт TutorMarket. Установка завершена; повторный запуск с сохранением данных ещё не проверен. Добавлен scripts/check.ps1 и CLI tests/installation.php для активации, lint и проверки схемы, уникальных индексов, ролей и страниц. Тест в реальном WordPress ещё не выполнен исполнителем. Следующий контроль — получить вывод этой команды с локальной машины PO.

## 02.12.2026 — фактический результат 0.2.1

По скриншоту PO: PASS активация, загрузка класса Database, версия схемы, все пять InnoDB-таблиц и пять уникальных индексов, обе роли, pretty permalinks. FAIL четыре страницы. PHP lint не был выполнен корректно из-за разбора кавычек PowerShell; считать его пройденным нельзя. Вероятная причина ложного FAIL страниц — has_shortcode зависит от регистрации shortcode, а CLI активировал плагин после init в том же процессе. В 0.2.2 активация и проверка идут в разных PHP-процессах; отдельно проверяется регистрация shortcode, при отсутствии страницы создаётся только отсутствующая (существующая не перезаписывается). Добавлен PHP lint-скрипт с корректным ненулевым кодом при ошибках. Повторная проверка не выполнена.
