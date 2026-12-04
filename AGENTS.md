# Triangle Engine WS: инструкции для работы

## Область и контракты

`triangle/engine-ws` подключает WebSocket handshake и frame callbacks Triangle к Localzet Server. Исходники находятся в `src/`, тесты — в `tests/`. Сохраняй текущую последовательность проверки маршрута/middleware при upgrade и контракт callback для кадров. Engine HTTP и Engine WS объявлены взаимоисключающими в Composer.

Манифест требует PHP `^8.1`, Engine `^9.0`, Router `^2.0` и Middleware `^2.0`; README описывает линию 2.x для Server 7.1+. Проверяй фактические зависимости и реализацию при изменении runtime-совместимости.

## Проверки

```sh
composer test
composer run test:server7
```

`composer test` запускает PHPUnit из `tests/phpunit.xml`; `test:server7` вызывает `bash tools/test-server7-local.sh`. CI валидирует Composer, проверяет синтаксис PHP вне `vendor/` и выполняет объявленный test script на PHP 8.1–8.5.

В наборе есть проверки handshake, close, response compatibility и loopback runtime. Отдельная локальная Server 7 проверка может требовать зависимости или ресурсы, описанные в `tools/test-server7-local.sh`; сначала прочитай скрипт.
