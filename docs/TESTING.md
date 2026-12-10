# Актуальные проверки MarleVox 0.16.0

Администратор: [MARLEVOX-ADMIN.md](MARLEVOX-ADMIN.md) — два этапа интерфейса, реальные формы и транзакционный журнал решений.

Повестка преподавателя: [MARLEVOX-TUTOR-LESSONS.md](MARLEVOX-TUTOR-LESSONS.md) — состояния, подтверждение, отмена, локальные даты и мобильное представление.

Календарь: [MARLEVOX-CALENDAR.md](MARLEVOX-CALENDAR.md) — проверки диапазонов на БД и воспроизводимый набор Playwright для мыши, касаний, клавиатуры, часовых поясов и ошибок загрузки.

Результаты реальных финансовых, конкурентных и браузерных проверок этапов 4–5: [MARLEVOX-SCHEDULE-FINANCE.md](MARLEVOX-SCHEDULE-FINANCE.md). Команды запуска — в README. Среда: WordPress 7.2, PHP 8.3, MariaDB 11.8.9. MySQL из compose владельца отдельно не запускался.

Ниже сохранён исторический журнал TutorMarket; фразы «проверки не выполнены» относятся к указанным прежним версиям.

---

# Testing
PO screenshot (02.12.2026) confirms the previous Docker setup serves the WordPress language installer on localhost:8080. It does not confirm completed installation or persistence.

Current changes: plugin activation/schema, basic auth and profile/catalog code. Runtime tests pending. Run PHP lint on plugin source, then activate on a disposable installed WordPress site and verify five tables, repeated activation, roles, pages and registrations. Test mail via http://localhost:8025 (local Mailpit). Do not use real accounts/data. Financial and booking tests are not implemented yet.

## 02.12.2026 — установка

PO предоставил скриншот рабочей русскоязычной панели WordPress (версия 7.1.5 на скриншоте), сайт TutorMarket. Установка завершена; повторный запуск с сохранением данных ещё не проверен. Добавлен scripts/check.ps1 и CLI tests/installation.php для активации, lint и проверки схемы, уникальных индексов, ролей и страниц. Тест в реальном WordPress ещё не выполнен исполнителем. Следующий контроль — получить вывод этой команды с локальной машины PO.

## 02.12.2026 — фактический результат 0.2.1

По скриншоту PO: PASS активация, загрузка класса Database, версия схемы, все пять InnoDB-таблиц и пять уникальных индексов, обе роли, pretty permalinks. FAIL четыре страницы. PHP lint не был выполнен корректно из-за разбора кавычек PowerShell; считать его пройденным нельзя. Вероятная причина ложного FAIL страниц — has_shortcode зависит от регистрации shortcode, а CLI активировал плагин после init в том же процессе. В 0.2.2 активация и проверка идут в разных PHP-процессах; отдельно проверяется регистрация shortcode, при отсутствии страницы создаётся только отсутствующая (существующая не перезаписывается). Добавлен PHP lint-скрипт с корректным ненулевым кодом при ошибках. Повторная проверка не выполнена.

## Local authentication latency (02.12.2026)

PO measured guest pages at 38–70 ms, DB SELECT 1 at 0.1 ms, then Chrome Network showed admin-post.php redirect at 7.10 s and dashboard at 45 ms. Suspected synchronous WordPress update checks on admin_init (not confirmed by stage timing). Narrow local-only guard removes three core update-check callbacks only for POST tcs_login/tcs_register on admin-post.php. Normal WP admin, cron, production, AJAX, credentials, permissions and auth handlers unchanged. Server-Timing provides admin_init, auth_handler and total request durations in redirect headers. Scope unit test: `docker compose exec -T wordpress php /var/www/html/wp-content/plugins/tutor-core-system/tests/local-performance.php`. Browser retest required. No runtime result claimed.

## Local auth shutdown investigation (02.12.2026)

Chrome timing after update-check guard: TTFB 7.15 s; admin_init 2.21 ms; auth_handler 65.22 ms; request to wp_redirect 110.16 ms. About 7.04 s unaccounted for. WordPress >=6.9 registers _wp_cron on shutdown (https://developer.wordpress.org/reference/functions/wp_cron/). On local authentication/registration POST only, remove _wp_cron/wp_cron shutdown callbacks, leaving scheduled events and normal requests intact. Log full WP shutdown duration and time since redirect to Apache error log; optionally expose Server-Timing before headers are sent. No credentials in log. This is a targeted hypothesis, not proof; retest in browser and run `docker compose logs --tail=80 wordpress` if slow. No runtime test performed by executor.
