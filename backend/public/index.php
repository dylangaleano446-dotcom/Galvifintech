<?php
/**
 * GalviFintech Portal - API REST
 * Punto de entrada unico (front controller) de Slim Framework 4.
 * El cotizador y los reportes CSV los atiende el servicio Node.js (carpeta servicio-node).
 */
declare(strict_types=1);

use App\Config\Database;
use App\Controllers\AdminController;
use App\Controllers\AuthController;
use App\Controllers\ConsultaController;
use App\Controllers\DashboardController;
use App\Controllers\PresupuestoController;
use App\Controllers\TransaccionController;
use App\Middleware\AuthMiddleware;
use App\Middleware\CorsMiddleware;
use App\Middleware\SoloStaffMiddleware;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Factory\AppFactory;
use Slim\Routing\RouteCollectorProxy;

require _DIR_. '/../vendor/autoload.php';

date_default_timezone_set('America/Argentina/Buenos_Aires');

$config = require _DIR_ . '/../src/Config/config.php';
$db     = Database::conectar($config['db']);

// ---------------------------------------------------------------------
// Aplicacion y middlewares globales
// ---------------------------------------------------------------------
$app = AppFactory::create();
$app->setBasePath($config['app']['base_path']);

$app->addBodyParsingMiddleware();   // convierte el JSON del cuerpo en array
$app->addRoutingMiddleware();

$errores = $app->addErrorMiddleware($config['app']['debug'], true, true);
$errores->getDefaultErrorHandler()->forceContentType('application/json');

$app->add(new CorsMiddleware($config['app']['cors_origin'])); // se agrega al final: se ejecuta primero

// ---------------------------------------------------------------------
// Controladores (se crean una vez y reciben la conexion PDO)
// ---------------------------------------------------------------------
$auth          = new AuthController($db, $config['jwt']);
$transacciones = new TransaccionController($db);
$dashboard     = new DashboardController($db);
$presupuestos  = new PresupuestoController($db);
$admin         = new AdminController($db);
$consultas     = new ConsultaController($db);
$requiereLogin = new AuthMiddleware($config['jwt'], $db); // tambien controla que el abono este al dia
$soloStaff     = new SoloStaffMiddleware();

// ---------------------------------------------------------------------
// Rutas
// ---------------------------------------------------------------------
$app->group('/api', function (RouteCollectorProxy $api) use (
    $auth, $transacciones, $dashboard, $presupuestos, $admin, $consultas, $requiereLogin, $soloStaff
) {
    // Estado de la API (sirve para comprobar que Apache + Slim funcionan)
    $api->get('/health', function (Request $req, Response $res) {
        $res->getBody()->write(json_encode(['estado' => 'ok', 'servicio' => 'GalviFintech API', 'version' => '1.0.0']));
        return $res->withHeader('Content-Type', 'application/json');
    });

    // Rutas publicas
    $api->post('/auth/register', [$auth, 'registrar']);
    $api->post('/auth/login',    [$auth, 'login']);

    // Rutas privadas: requieren token JWT
    $api->group('', function (RouteCollectorProxy $privado) use ($auth, $transacciones, $dashboard, $presupuestos, $consultas) {
        $privado->get('/auth/me', [$auth, 'me']);

        $privado->get('/transacciones',                 [$transacciones, 'listar']);
        $privado->post('/transacciones',                [$transacciones, 'crear']);
        $privado->put('/transacciones/{id:[0-9]+}',     [$transacciones, 'actualizar']);
        $privado->delete('/transacciones/{id:[0-9]+}',  [$transacciones, 'eliminar']);

        $privado->get('/dashboard/resumen',             [$dashboard, 'resumen']);

        $privado->get('/presupuestos',                  [$presupuestos, 'listar']);
        $privado->post('/presupuestos',                 [$presupuestos, 'guardar']);

        // Atencion al cliente (UC10)
        $privado->get('/consultas',                     [$consultas, 'listarPropias']);
        $privado->post('/consultas',                    [$consultas, 'crear']);
    })->add($requiereLogin);

    // Panel de administracion: solo personal de GalviFintech (rol staff)
    // Slim ejecuta primero el ultimo middleware agregado: login -> staff -> ruta
    $api->group('/admin', function (RouteCollectorProxy $adm) use ($admin, $consultas) {
        $adm->get('/clientes',  [$admin, 'clientes']);
        $adm->post('/clientes', [$admin, 'crearCliente']);
        $adm->get('/pagos',     [$admin, 'pagos']);
        $adm->post('/pagos',    [$admin, 'registrarPago']);

        // Atencion al cliente (UC11)
        $adm->get('/consultas',                  [$consultas, 'adminListar']);
        $adm->put('/consultas/{id:[0-9]+}',      [$consultas, 'adminResponder']);
    })->add($soloStaff)->add($requiereLogin);
});

$app->run();
