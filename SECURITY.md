# Security policy

## Supported versions

Security reports are evaluated against the current default branch. No backport schedule is published for older releases; use the latest compatible release and verify the installed package version.

## Report a vulnerability

Report suspected vulnerabilities privately to [security@localzet.com](mailto:security@localzet.com). Do not publish exploit details in an issue, discussion, or pull request. Include the affected `triangle/engine-ws` version, PHP and Localzet Server versions, runtime backend, impact, and a minimal reproduction using synthetic data. Do not send credentials, customer data, or production traffic.

Reports are investigated as availability permits. No response-time or remediation SLA is published. Coordinate public disclosure after a fix or mitigation is available.

## Deployment boundary

Applications remain responsible for WebSocket authentication, origin checks, trusted proxy configuration, TLS, message-size and timeout limits, and authorization of each application action. A successful handshake does not authenticate a user or authorize a message.

---

# Политика безопасности

## Поддерживаемые версии

Сообщения о безопасности рассматриваются для текущей основной ветки. График переноса исправлений на старые версии не опубликован; используйте совместимый актуальный релиз и проверьте установленную версию пакета.

## Сообщить об уязвимости

Отправьте сообщение конфиденциально на [security@localzet.com](mailto:security@localzet.com). Не публикуйте детали эксплуатации в issue, обсуждении или pull request. Укажите версию `triangle/engine-ws`, PHP и Localzet Server, runtime backend, влияние проблемы и минимальное воспроизведение на синтетических данных. Не отправляйте учётные данные, данные клиентов или production-трафик.

Сообщения рассматриваются по мере доступности команды; сроки ответа и исправления не обещаются. Согласуйте публичное раскрытие после появления исправления или меры снижения риска.

## Граница ответственности при эксплуатации

Приложение отвечает за аутентификацию WebSocket, проверку Origin, доверенные прокси, TLS, ограничения размера сообщений и времени ожидания, а также авторизацию каждого действия. Успешное рукопожатие не подтверждает личность пользователя и не разрешает отправку сообщений.
