<?php declare(strict_types=1);

/**
 * @package     Triangle Websocket Component
 * @link        https://github.com/Triangle-org/Websocket
 *
 * @author      Ivan Zorin <creator@localzet.com>
 * @copyright   Copyright © 2016-2026 Localzet Group. All rights reserved.
 * @license     https://www.gnu.org/licenses/agpl-3.0 GNU Affero General Public License v3.0
 *
 *              This program is free software: you can redistribute it and/or modify
 *              it under the terms of the GNU Affero General Public License as published
 *              by the Free Software Foundation, either version 3 of the License, or
 *              (at your option) any later version.
 *
 *              This program is distributed in the hope that it will be useful,
 *              but WITHOUT ANY WARRANTY; without even the implied warranty of
 *              MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 *              GNU Affero General Public License for more details.
 *
 *              You should have received a copy of the GNU Affero General Public License
 *              along with this program.  If not, see <https://www.gnu.org/licenses/>.
 *
 *              For any questions, please contact <triangle@localzet.com>
 */

namespace Triangle\Ws;

use Closure;
use ErrorException;
use InvalidArgumentException;
use localzet\Server;
use localzet\Server\Connection\TcpConnection;
use localzet\Server\Protocols\Http;
use localzet\Server\Protocols\Websocket;
use Monolog\Logger;
use Psr\Container\ContainerExceptionInterface;
use Psr\Container\ContainerInterface;
use Psr\Container\NotFoundExceptionInterface;
use ReflectionClass;
use ReflectionException;
use ReflectionFunction;
use ReflectionFunctionAbstract;
use ReflectionMethod;
use ReflectionNamedType;
use Throwable;
use Triangle\Engine\Autoload;
use Triangle\Engine\Config;
use Triangle\Engine\Context;
use Triangle\Engine\Path;
use Triangle\Engine\Plugin;
use Triangle\Exception\ExceptionHandler;
use Triangle\Exception\ExceptionHandlerInterface;
use Triangle\Middleware\Bootstrap as Middleware;
use Triangle\Middleware\MiddlewareInterface;
use Triangle\Request;
use Triangle\Response;
use Triangle\Router;
use Triangle\Router\Dispatcher;
use Triangle\Router\RouteObject;
use function array_merge;
use function array_reduce;
use function array_values;
use function count;
use function current;
use function explode;
use function get_class_methods;
use function gettype;
use function in_array;
use function is_a;
use function is_array;
use function is_string;
use function key;
use function method_exists;
use function next;
use function strtolower;
use function trim;

/**
 * Class App
 */
class App extends \Triangle\Engine\App
{
    /**
     * @var array
     */
    protected static array $connectionsMap = [];

    /**
     * @var array<string, string> Маппинг object_id соединения к UUID
     */
    protected static array $connectionUuids = [];

    /**
     * Реакция на HTTP-рукопожатие перед WS-соединением
     * @param TcpConnection $connection
     * @param Http\Request $request
     * @return Http\Response|null
     * @throws Throwable
     */
    public function onWebsocketConnect(TcpConnection &$connection, Http\Request $request): ?Http\Response
    {
        try {
            // Генерация уникального идентификатора для соединения
            $uuid = generateId();
            static::$connectionUuids[spl_object_id($connection)] = $uuid;
            $path = $request->path();

            if (!static::isOriginAllowed($request)) {
                unset(static::$connectionUuids[spl_object_id($connection)]);
                static::close_http($connection, 403);
                return null;
            }

            // Preserve the handshake request for route and frame handling.
            $frameRequest = new Request((string)$request);
            $frameRequest->connection = $connection;
            $connection->context->triangleRequest = $frameRequest;

            // Установка контекста соединения
            Context::set(TcpConnection::class, $connection);

            // Проверка безопасности URL
            if (static::unsafeUri($path)) {
                static::close_http($connection, 422);
                return null;
            }

            // Диспетчеризация маршрута на основе пути запроса
            $routeInfo = Router::dispatch('GET', $request->path());
            $middlewares = [];
            switch ($routeInfo[0]) {
                case Dispatcher::FOUND:
                    // Маршрут найден
                    $routeInfo[0] = 'route';
                    $callback = $routeInfo[1];
                    $args = !empty($routeInfo[2]) ? $routeInfo[2] : [];
                    $route = clone $routeInfo[3];
                    $app = $controller = $action = '';

                    // Установка параметров маршрута, если они есть
                    if ($args) {
                        $route->setParams($args);
                    }

                    // Получение middleware для маршрута
                    foreach ($route->getMiddleware() as $className) {
                        $middlewares[] = [$className, 'process'];
                    }

                    // Определение контроллера и действия
                    if (is_array($callback)) {
                        $controller = $callback[0];
                        $plugin = Plugin::app_by_class($controller);
                        $app = static::getAppByController($controller);
                        $action = static::getRealMethod($controller, $callback[1]) ?? '';
                    } else {
                        $plugin = Plugin::app_by_path($path);
                    }

                    // Получаем обратный вызов
                    $callback = static::getCallback($plugin, $app, $callback, $args, true, $middlewares);
                    // Собираем обратные вызовы
                    static::collectCallbacks($path, [$callback, $plugin, $app, $controller ?: '', $action, $route]);
                    // Store route metadata for the frame handler without invoking it during handshake.
                    static::getCallbacks($path, $frameRequest);
                    if ($response = static::checkHandshake($plugin, $app, $callback, $args ?? [], $route, $request)) {
                        return $response;
                    }
                    break;
                case Dispatcher::NOT_FOUND:
                    // Парсим контроллер и действие из пути
                    $controllerAndAction = static::parseControllerAction($path);

                    // Получаем плагин по пути или из контроллера и действия
                    $plugin = $controllerAndAction['plugin'] ?? Plugin::app_by_path($path);

                    // Если контроллер и действие не найдены или маршрут по умолчанию отключен
                    if (!$controllerAndAction
                        || Router::isDefaultRouteDisabled($plugin, $controllerAndAction['app'] ?: '*')
                        || Router::isDefaultRouteDisabled($controllerAndAction['controller'])
                        || Router::isDefaultRouteDisabled([$controllerAndAction['controller'], $controllerAndAction['action']])
                    ) { // Устанавливаем плагин в запросе
                        $request->plugin = $plugin;

                        // Получаем обратный вызов для отката
                        $fallback = Router::getFallback($plugin ?? '');

                        // Устанавливаем приложение, контроллер и действие в запросе
                        $request->app = $request->controller = $request->action = '';

                        // Отправляем обратный вызов
                        static::close_http($connection, $fallback ? $fallback($request) : 404);
                        return null;
                    }

                    $app = $controllerAndAction['app'];
                    $controller = $controllerAndAction['controller'];
                    $action = $controllerAndAction['action'];

                    // Получение callback для контроллера и действия
                    $callback = static::getCallback($plugin, $app, [$controller, $action]);
                    // Собираем обратные вызовы
                    static::collectCallbacks($path, [$callback, $plugin, $app, $controller, $action, null]);
                    // Store route metadata for the frame handler without invoking it during handshake.
                    static::getCallbacks($path, $frameRequest);
                    if ($response = static::checkHandshake($plugin, $app, [$controller, $action], [], [], $request)) {
                        return $response;
                    }
                    break;
                case Dispatcher::METHOD_NOT_ALLOWED:
                    // Метод не поддерживается
                    static::close_http($connection, 405);
                    return null;
            }

            // Обновление карты соединений
            $uuid = static::$connectionUuids[spl_object_id($connection)] ?? null;
            if ($uuid) {
                if (!isset(static::$connectionsMap[$path])) {
                    static::$connectionsMap[$path] = [$uuid => $connection];
                } else {
                    static::$connectionsMap[$path][$uuid] = $connection;
                }
            }

            // Route callbacks process frames after the WebSocket upgrade succeeds.
            return null;
        } catch (Throwable $e) {
            $response = static::exceptionResponse($e, $request);
            static::close_http($connection, $response instanceof Response ? $response : 500);
            return null;
        } finally {
            Context::destroy();
        }
    }

    /**
     * Функция для обработки сообщений.
     *
     * @param mixed $connection Соединение TCP.
     * @param mixed $request Запрос.
     * @return void
     * @throws Throwable
     */
    public function onMessage(mixed &$connection, mixed $request): void
    {
        // Буферизация запроса
        $buffer = $request;
        $frameRequest = null;
        Context::set(TcpConnection::class, $connection);

        try {
            /** @var Request|null $request */
            $request = $connection->context->triangleRequest ?? null;
            if (!$request instanceof Request) {
                static::close($connection, 1011, 'Missing WebSocket request context');
                return;
            }
            $frameRequest = $request;
            $frameRequest->ws_buffer = $buffer;

            // Установка контекста запроса
            Context::set(Request::class, $frameRequest);

            // Получение пути запроса
            $path = $frameRequest->path();

            // Проверка наличия callback для данного пути
            if (isset(static::$callbacks[$path])) {
                $callback = static::getCallbacks($path, $frameRequest);
                // Отправка ответа с использованием callback
                static::send($connection, $callback($frameRequest));
                return;
            }

            // Закрытие соединения с кодом 404, если callback не найден
            static::close($connection, 404);
        } catch (Throwable $e) {
            // Отправка ответа с информацией об исключении
            if ($frameRequest instanceof Request) {
                static::send($connection, static::exceptionResponse($e, $frameRequest));
            } else {
                static::close($connection, 1011, 'Invalid WebSocket request context');
            }
        } finally {
            Context::destroy();
        }
    }

    /**
     * Функция для получения обратного вызова.
     *
     * @param string|null $plugin Плагин.
     * @param string $app
     * @param mixed $call Вызов.
     * @param array $args Аргументы.
     * @param bool $withGlobalMiddleware
     * @param array|null $middlewares
     * @return callable|Closure Возвращает обратный вызов.
     */
    public static function getCallback(?string $plugin, string $app, mixed $call, array $args = [], bool $withGlobalMiddleware = true, ?array $middlewares = [], bool $handshakeOnly = false, ?bool &$handlerInvoked = null): callable|Closure
    {
        $plugin ??= '';
        $isController = is_array($call) && is_string($call[0]);
        $container = config('container', plugin: $plugin) ?? config('container');
        $middlewares = array_merge(
            Middleware::getMiddleware($plugin, $app, $isController ? $call[0] : '', null, $withGlobalMiddleware),
            $middlewares
        );

        // Создаем экземпляры промежуточного ПО
        foreach ($middlewares as $key => $item) {
            $middleware = $item[0];
            if (is_string($middleware)) {
                $middleware = $container->get($middleware);
            } elseif ($middleware instanceof Closure) {
                $middleware = call_user_func($middleware, $container);
            }
            if (!$middleware instanceof MiddlewareInterface) {
                throw new InvalidArgumentException('Неподдерживаемый тип middleware');
            }
            $middlewares[$key][0] = $middleware;
        }

        if ($handshakeOnly) {
            $callback = static function () use (&$handlerInvoked): Response {
                $handlerInvoked = true;
                return new Response(200);
            };

            return static::wrapMiddleware($middlewares, $callback);
        }

        // Проверяем, нужно ли внедрять зависимости в вызов
        $needInject = static::isScalarFrameCallback($call)
            ? false
            : static::isNeedInject($call, $args);
        $anonymousArgs = array_values($args);
        if ($isController) {
            $controllerReuse = config('app.controller_reuse', true, $plugin);
            if (!$controllerReuse) {
                if ($needInject) {
                    $call = function ($request) use ($call, $plugin, $args, $container) {
                        $call[0] = $container->make($call[0]);
                        $reflector = static::getReflector($call);
                        $args = array_values(static::resolveMethodDependencies($container, $request, array_merge($request->all(), $args), $reflector, config('app.debug', false, $plugin)));
                        return $call(...$args);
                    };
                    $needInject = false;
                } else {
                    $call = function ($request, ...$anonymousArgs) use ($call, $plugin, $container) {
                        $call[0] = $container->make($call[0]);
                        return $call($request, ...$anonymousArgs);
                    };
                }
            } else {
                $call[0] = $container->get($call[0]);
            }
        }

        // Если нужно внедрить зависимости, внедряем их
        if ($needInject) {
            $call = static::resolveInject($plugin, $call, $args);
        }

        $callback = function ($request) use ($call, $anonymousArgs) {
            try {
                $buffer = $request instanceof Request ? $request->getData() : $request;
                $response = $anonymousArgs ? $call($buffer, ...$anonymousArgs) : $call($buffer);
            } catch (Throwable $e) {
                return static::exceptionResponse($e, $request);
            }

            return static::normalizeResponse($response);
        };

        return static::wrapMiddleware($middlewares, $callback);
    }

    private static function isScalarFrameCallback(mixed $call): bool
    {
        if (is_array($call) && !method_exists($call[0], $call[1])) {
            return false;
        }

        $parameters = static::getReflector($call)->getParameters();
        if (count($parameters) !== 1) {
            return false;
        }

        $type = $parameters[0]->getType();
        return $type instanceof ReflectionNamedType
            && $type->isBuiltin()
            && in_array($type->getName(), ['string', 'mixed'], true);
    }

    protected static function wrapMiddleware(array $middlewares, callable $callback): callable|Closure
    {
        return $middlewares ? array_reduce($middlewares, function ($carry, $pipe) {
            return function ($request) use ($carry, $pipe) {
                try {
                    return $pipe($request, $carry);
                } catch (Throwable $e) {
                    return static::exceptionResponse($e, $request);
                }
            };
        }, $callback) : $callback;
    }

    protected static function normalizeResponse(mixed $response): Response
    {
        if ($response instanceof Response) {
            return $response;
        }

        if ($response instanceof Http\Response) {
            $normalized = new Response(
                $response->getStatusCode(),
                $response->getHeaders(),
                $response->rawBody() ?? '',
            );

            if ($response instanceof \Triangle\Engine\Response && ($exception = $response->exception())) {
                $normalized->exception($exception);
            }

            return $normalized;
        }

        return new Response(200, [], static::stringify($response));
    }

    protected static function checkHandshake(?string $plugin, string $app, mixed $call, array $args, RouteObject|null $route, Http\Request $request): ?Http\Response
    {
        $handlerInvoked = false;
        $routeMiddleware = $route ? array_map(static fn ($class): array => [$class, 'process'], $route->getMiddleware()) : [];
        $callback = static::getCallback($plugin, $app, $call, $args, true, $routeMiddleware, true, $handlerInvoked);
        $response = $callback($request);

        if (!$handlerInvoked || ($response instanceof Http\Response && $response->getStatusCode() >= 300)) {
            return $response instanceof Http\Response ? $response : new Http\Response(403);
        }

        return null;
    }

    /**
     * @param TcpConnection $connection
     * @return void
     */
    public function onClose(mixed &$connection): void
    {
        Context::set(TcpConnection::class, $connection);

        try {
            // Обновление карты соединений
            $connectionId = spl_object_id($connection);
            $uuid = static::$connectionUuids[$connectionId] ?? null;
            $request = $connection->context->triangleRequest ?? null;
            if ($uuid && $request instanceof Request) {
                $path = $request->path();
                if (isset(static::$connectionsMap[$path][$uuid])) {
                    unset(static::$connectionsMap[$path][$uuid]);
                }
            }
            unset(static::$connectionUuids[$connectionId]);
            unset($connection->context->triangleRequest);
        } finally {
            Context::destroy();
        }
    }

    /**
     * Отправка данных всем соединениям.
     *
     * @param string|Http\Response|null $data Данные для отправки.
     * @param bool $excludeCurrent Исключить текущее соединение.
     * @return void
     * @throws Throwable
     */
    public static function sendToAll(string|Http\Response|null $data = null, bool $excludeCurrent = false): void
    {
        // Проходим по всем серверам
        foreach (static::$server::getAllServers() as $server) {
            // Проходим по всем соединениям сервера
            foreach ($server->connections as $id => $connection) {
                // Исключаем текущее соединение, если это указано
                if ($excludeCurrent) {
                    $currentConnection = static::connection();
                    $currentConnectionId = $currentConnection ? spl_object_id($currentConnection) : null;
                    $connectionId = spl_object_id($connection);
                    if ($currentConnectionId && $currentConnectionId === $connectionId) {
                        continue;
                    }
                }
                // Отправляем данные соединению
                static::send($connection, $data);
            }
        }
    }

    /**
     * Отправка данных группе соединений.
     *
     * @param string|Http\Response|null $data Данные для отправки.
     * @param bool $excludeCurrent Исключить текущее соединение.
     * @return void
     * @throws Throwable
     */
    public static function sendToGroup(string|Http\Response|null $data = null, bool $excludeCurrent = false): void
    {
        // Получаем путь запроса текущего соединения
        $currentConnection = static::connection();
        $request = $currentConnection?->context->triangleRequest ?? null;
        $path = $request instanceof Request ? $request->path() : '';
        $currentUuid = null;
        if ($currentConnection && $excludeCurrent) {
            $currentConnectionId = spl_object_id($currentConnection);
            $currentUuid = static::$connectionUuids[$currentConnectionId] ?? null;
        }
        // Проходим по всем соединениям в карте соединений для данного пути
        foreach (static::$connectionsMap[$path] ?? [] as $uuid => $connection) {
            // Исключаем текущее соединение, если это указано
            if ($excludeCurrent && $uuid === $currentUuid) continue;
            // Отправляем данные соединению
            static::send($connection, $data);
        }
    }

    /**
     * Отправка данных конкретному соединению.
     *
     * @param TcpConnection|mixed $connection Соединение TCP.
     * @param string|Http\Response|null $data Данные для отправки.
     * @throws Throwable
     */
    protected static function send(TcpConnection $connection, string|Http\Response|null $data = null): void
    {
        if ($data === null) {
            return;
        }

        $connection->send(is_string($data) ? $data : ($data->rawBody() ?? ''));
    }

    /**
     * Закрытие соединения с отправкой статуса и данных.
     *
     * @param TcpConnection $connection Соединение TCP.
     * @param int $status Статус закрытия.
     * @param mixed|null $data Данные для отправки.
     * @return void
     * @throws Throwable
     */
    public static function close(TcpConnection $connection, int $status = 204, mixed $data = null): void
    {
        // Закрываем соединение с отправкой JSON-ответа
        $connection->close(static::encodeJsonPayload([
            'status' => $status,
            'data' => $data ?? Http\Response::PHRASES[$status],
        ]));
    }

    /**
     * Закрытие HTTP-соединения с отправкой статуса и данных.
     *
     * @param TcpConnection $connection Соединение TCP.
     * @param int|Http\Response $status Статус закрытия или объект ответа.
     * @param mixed|null $data Данные для отправки.
     * @return void
     * @throws Throwable
     */
    public static function close_http(TcpConnection $connection, int|Http\Response $status = 204, mixed $data = null): void
    {
        $headers = [];
        if ($status instanceof Http\Response) {
            $headers = $status->getHeaders();
            foreach ($headers as $name => $_) {
                if (in_array(strtolower((string)$name), ['content-length', 'transfer-encoding'], true)) {
                    unset($headers[$name]);
                }
            }
            if ($status instanceof Response && ($e = $status->exception())) {
                $data = $e->getMessage();
            } else {
                $data = $status->rawBody();
            }
            $status = $status->getStatusCode();
        }
        $connection->close((string)new Http\Response($status, $headers, static::encodeJsonPayload([
            'status' => $status,
            'data' => $data ?? Server\Protocols\Http\Response::PHRASES[$status],
        ])), true);
    }

    private static function encodeJsonPayload(array $payload): string
    {
        return \json_encode(
            $payload,
            JSON_NUMERIC_CHECK | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR,
        );
    }

    private static function isOriginAllowed(Http\Request $request): bool
    {
        $origin = $request->header('origin');
        if ($origin === null) {
            return true;
        }
        if (!is_string($origin)) {
            return false;
        }

        $normalizedOrigin = static::normalizeOrigin($origin);
        if ($normalizedOrigin === null) {
            return false;
        }

        $allowedOrigins = Config::get('ws.allowed_origins', []);
        if (!is_array($allowedOrigins)) {
            return false;
        }
        foreach ($allowedOrigins as $allowedOrigin) {
            if (is_string($allowedOrigin) && static::normalizeOrigin($allowedOrigin) === $normalizedOrigin) {
                return true;
            }
        }

        $host = $request->host();
        if ($host === null) {
            return false;
        }

        $scheme = $request->isSecure() ? 'https' : 'http';
        return static::normalizeOrigin($scheme . '://' . $host) === $normalizedOrigin;
    }

    private static function normalizeOrigin(string $origin): ?string
    {
        $parts = parse_url(trim($origin));
        if (!is_array($parts)
            || !isset($parts['scheme'], $parts['host'])
            || !in_array(strtolower($parts['scheme']), ['http', 'https'], true)
            || isset($parts['user'])
            || isset($parts['pass'])
            || isset($parts['path'])
            || isset($parts['query'])
            || isset($parts['fragment'])) {
            return null;
        }

        $scheme = strtolower($parts['scheme']);
        $host = strtolower(rtrim($parts['host'], '.'));
        if ($host === '') {
            return null;
        }

        $port = $parts['port'] ?? ($scheme === 'https' ? 443 : 80);
        if ($port < 1 || $port > 65535) {
            return null;
        }

        $host = str_contains($host, ':') ? '[' . trim($host, '[]') . ']' : $host;
        return $scheme . '://' . $host . ':' . $port;
    }

}
