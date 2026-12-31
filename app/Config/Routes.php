<?php

namespace Config;

// Create a new instance of our RouteCollection class.
$routes = Services::routes();

/*
 * --------------------------------------------------------------------
 * Router Setup
 * --------------------------------------------------------------------
 */
$routes->setDefaultNamespace('App\Controllers');
$routes->setDefaultController('Home');
$routes->setDefaultMethod('index');
$routes->setTranslateURIDashes(false);
$routes->set404Override();
// The Auto Routing (Legacy) is very dangerous. It is easy to create vulnerable apps
// where controller filters or CSRF protection are bypassed.
// If you don't want to define all routes, please use the Auto Routing (Improved).
// Set `$autoRoutesImproved` to true in `app/Config/Feature.php` and set the following to true.
$routes->setAutoRoute(false);

/*
 * --------------------------------------------------------------------
 * Route Definitions
 * --------------------------------------------------------------------
 */

// We get a performance increase by specifying the default
// route since we don't have to scan directories.
$routes->get('/', 'Home::index');

// Player portal: separate identity/session from the legacy administrative area.
$routes->group('app', function ($routes) {
    $routes->get('/', 'PlayerPortal::index');
    $routes->get('login', 'PlayerPortal::login');
    $routes->post('login', 'PlayerPortal::authenticate', ['filter' => 'csrf']);
    $routes->get('registro', 'PlayerPortal::register');
    $routes->post('registro', 'PlayerPortal::createAccount', ['filter' => 'csrf']);
    $routes->get('verificar-email', 'PlayerPortal::verification');
    $routes->post('verificar-email/reenviar', 'PlayerPortal::resendVerification', ['filter' => 'csrf']);
    $routes->get('recuperar-clave', 'PlayerPortal::forgotPassword');
    $routes->post('recuperar-clave', 'PlayerPortal::sendReset', ['filter' => 'csrf']);
    $routes->get('logout', 'PlayerPortal::logout');
    $routes->group('', ['filter' => 'playerAuth'], function ($routes) {
        $routes->get('perfil', 'PlayerPortal::profile');
        $routes->get('perfil/publico', 'PlayerMatches::publicProfilePreview');
        $routes->get('ranking', 'PlayerPortal::ranking');
        $routes->post('perfil', 'PlayerPortal::updateProfile', ['filter' => 'csrf']);
        $routes->get('reservas', 'PlayerBookings::index');
        $routes->get('mis-reservas', 'PlayerBookings::index');
        $routes->get('reservas/disponibilidad', 'PlayerBookings::availability');
        $routes->post('reservas/cotizar', 'PlayerBookings::quote', ['filter' => 'csrf']);
        $routes->post('reservas/crear', 'MercadoPago::setPreference', ['filter' => 'csrf']);
        $routes->get('reservas/detalle/(:num)', 'PlayerBookings::detail/$1');
        $routes->get('reservas/detalle/(:num)/descargar', 'PlayerBookings::downloadPdf/$1');
        $routes->get('partidos', 'PlayerMatches::index');
        $routes->get('partidos/crear', 'PlayerMatches::create');
        $routes->get('partidos/detalle/(:num)', 'PlayerMatches::detail/$1');
        $routes->get('partidos/chat/conversaciones', 'PlayerMatches::chatConversations');
        $routes->get('partidos/(:num)/chat', 'PlayerMatches::chat/$1');
        $routes->post('partidos/(:num)/chat', 'PlayerMatches::sendChatMessage/$1', ['filter' => 'csrf']);
        $routes->post('partidos/(:num)/chat/leido', 'PlayerMatches::markChatRead/$1', ['filter' => 'csrf']);
        $routes->post('partidos/(:num)/chat/(:num)/fijar', 'PlayerMatches::pinChatMessage/$1/$2', ['filter' => 'csrf']);
        $routes->post('partidos/(:num)/chat/(:num)/desfijar', 'PlayerMatches::unpinChatMessage/$1/$2', ['filter' => 'csrf']);
        $routes->get('jugadores/(:num)', 'PlayerMatches::publicProfile/$1');
        $routes->get('mis-partidos', 'PlayerMatches::mine');
        $routes->get('notificaciones/leer/(:num)', 'PlayerNotifications::read/$1');
        $routes->get('notificaciones/nuevas', 'PlayerNotifications::latest');
        $routes->post('partidos/publicar', 'PlayerMatches::publish', ['filter' => 'csrf']);
        $routes->post('partidos/(:num)/unirse', 'PlayerMatches::join/$1', ['filter' => 'csrf']);
        $routes->post('partidos/(:num)/pago/crear', 'PlayerMatches::createParticipantPayment/$1', ['filter' => 'csrf']);
        $routes->post('partidos/(:num)/solicitud/cancelar', 'PlayerMatches::cancelRequest/$1', ['filter' => 'csrf']);
        $routes->post('partidos/solicitudes/(:num)/(:alpha)', 'PlayerMatches::decide/$1/$2', ['filter' => 'csrf']);
        $routes->post('partidos/(:num)/confirmar-completitud', 'PlayerMatches::confirmCompletion/$1', ['filter' => 'csrf']);
        $routes->post('partidos/(:num)/(:alpha)', 'PlayerMatches::close/$1/$2', ['filter' => 'csrf']);
        $routes->post('partidos/(:num)/retirarse', 'PlayerMatches::leave/$1', ['filter' => 'csrf']);
    });
    // Enlace público firmado para compartir el PDF del organizador.
    $routes->get('reservas/compartir/(:num)/(:segment)', 'PlayerBookings::sharedPdf/$1/$2');
});
$routes->post('formInfo', 'Home::infoReserva');
$routes->post('checkClosure', 'Home::checkClosure');
$routes->get('getUpcomingClosure', 'Home::getUpcomingClosure');
$routes->get('getDataMp', 'Home::getDataMp');
$routes->post('deleteRejected', 'Home::deleteRejected', ['filter' => 'csrf']);

$routes->post('setPreference', 'MercadoPago::setPreference');
$routes->post('cancelPendingMpReservation', 'MercadoPago::cancelPendingMpReservation');
$routes->post('savePreferenceIds', 'MercadoPago::savePreferenceIds');
$routes->get('payment/success', 'MercadoPago::success');
$routes->get('payment/failure', 'MercadoPago::failure');
$routes->post('payment/webhook', 'MercadoPago::webhook');

$routes->group('auth', function ($routes) {
    $routes->post('register', 'Auth::dbRegister', ['filter' => 'csrf']);
    $routes->get('registerWindow', 'Auth::registerWindow');
    $routes->get('logOut', 'Auth::log_out');
    $routes->get('login', 'Auth::index');
    $routes->post('login', 'Auth::login');
    $routes->get('register', 'Auth::register');
});

$routes->post('saveBooking', 'Bookings::saveBooking');
$routes->get('getBookings/(:any)', 'Bookings::getBookings/$1');
$routes->get('getBooking/(:any)', 'Bookings::getBooking/$1');
$routes->get('bookingPdf/(:any)', 'Bookings::bookingPdf/$1');


$routes->get('getFields', 'Fields::getFields');
$routes->get('getField/(:any)', 'Fields::getField/$1');

$routes->get('getRate', 'Rate::getRate');

$routes->get('getOffersRate', 'Offers::getOffersRate');

$routes->get('getNocturnalTime', 'Time::getNocturnalTime');

$routes->get('customers/register', 'Customers::register');
$routes->get('customers/registerWindow', 'Customers::registerWindow');
$routes->post('customers/register', 'Customers::dbRegister');
$routes->post('customers/registerAjax', 'Customers::registerAjax');
$routes->get('getCustomer/(:any)', 'Customers::getCustomer/$1');
$routes->post('customers/getApplicableOffer', 'Customers::getApplicableOffer');

$routes->get('getUser/(:any)', 'Users::getUser/$1');
$routes->post('editUser', 'Users::editUser');


$routes->group('', ['filter' => 'auth'], function ($routes) {

    $routes->get('upload', 'Upload::index');
    $routes->post('upload/upload', 'Upload::upload');
    $routes->get('deleteBackground', 'Upload::deleteBackground');

    $routes->get('configMpView', 'Superadmin::configMpView');
    $routes->post('configMp', 'Superadmin::configMp');
    $routes->get('abmAdmin', 'Superadmin::index');
    $routes->get('admin/portal', 'PlayerPortalAdmin::index');
    $routes->get('admin/portal/jugadores/listado', 'PlayerPortalAdmin::playerDirectoryJson');
    $routes->get('admin/portal/servicios/(:num)', 'PlayerPortalAdmin::serviceSettings/$1');
    $routes->get('admin/portal/servicios/(:num)/canchas/(:num)', 'PlayerPortalAdmin::fieldSettings/$1/$2');
    $routes->post('admin/portal/servicios/(:num)/franjas/guardar', 'PlayerPortalAdmin::saveServicePriceWindow/$1', ['filter' => 'csrf']);
    $routes->post('admin/portal/servicios/(:num)/franjas/grilla/guardar', 'PlayerPortalAdmin::saveServicePriceSlots/$1', ['filter' => 'csrf']);
    $routes->post('admin/portal/servicios/(:num)/franjas/(:num)/eliminar', 'PlayerPortalAdmin::deleteServicePriceWindow/$1/$2', ['filter' => 'csrf']);
    $routes->post('admin/portal/guardar', 'PlayerPortalAdmin::save', ['filter' => 'csrf']);
    $routes->post('admin/portal/configuracion/guardar', 'PlayerPortalAdmin::savePortalSettings', ['filter' => 'csrf']);
    $routes->get('admin/portal/configuracion/pagos', 'PlayerPortalAdmin::paymentSettings');
    $routes->post('admin/portal/configuracion/pagos/guardar', 'PlayerPortalAdmin::savePaymentSettings', ['filter' => 'csrf']);
    $routes->post('admin/portal/configuracion/servicios/(:num)', 'PlayerPortalAdmin::saveServiceSettings/$1', ['filter' => 'csrf']);
    $routes->post('admin/portal/servicios/(:num)/canchas/(:num)/guardar', 'PlayerPortalAdmin::saveFieldSettings/$1/$2', ['filter' => 'csrf']);
    $routes->post('admin/portal/notificaciones/reintentar', 'PlayerPortalAdmin::retryMatchNotifications', ['filter' => 'csrf']);
    $routes->post('admin/portal/devoluciones/reintentar', 'PlayerPortalAdmin::retryMatchRefunds', ['filter' => 'csrf']);
    $routes->post('admin/portal/jugadores/(:num)/guardar', 'PlayerPortalAdmin::updatePlayer/$1', ['filter' => 'csrf']);
    $routes->post('admin/portal/jugadores/(:num)/estado', 'PlayerPortalAdmin::togglePlayer/$1', ['filter' => 'csrf']);
    $routes->post('admin/portal/jugadores/(:num)/verificar-email', 'PlayerPortalAdmin::verifyPlayerEmail/$1', ['filter' => 'csrf']);
    $routes->get('admin/portal/jugadores/(:num)/reputacion', 'PlayerPortalAdmin::playerReputation/$1');
    $routes->post('admin/portal/jugadores/(:num)/reputacion/ajustar', 'PlayerPortalAdmin::adjustPlayerReputation/$1', ['filter' => 'csrf']);
    $routes->post('admin/portal/descuentos/guardar', 'PlayerPortalAdmin::saveDiscount', ['filter' => 'csrf']);
    $routes->post('admin/portal/descuentos/(:num)/estado', 'PlayerPortalAdmin::toggleDiscount/$1', ['filter' => 'csrf']);
    $routes->post('admin/portal/reservas/(:num)/partido', 'PlayerPortalAdmin::createMatchFromBooking/$1', ['filter' => 'csrf']);
    $routes->get('admin/portal/reservas/(:num)/jugadores', 'PlayerPortalAdmin::manageBookingPlayers/$1');
    $routes->post('admin/portal/solicitudes/(:num)/(:alpha)', 'PlayerPortalAdmin::matchDecision/$1/$2', ['filter' => 'csrf']);
    $routes->post('admin/portal/partidos/(:num)/participantes/agregar', 'PlayerPortalAdmin::addParticipant/$1', ['filter' => 'csrf']);
    $routes->post('admin/portal/partidos/(:num)/participantes/(:num)/quitar', 'PlayerPortalAdmin::removeParticipant/$1/$2', ['filter' => 'csrf']);
    $routes->post('admin/portal/partidos/(:num)/estado', 'PlayerPortalAdmin::toggleMatch/$1', ['filter' => 'csrf']);
    $routes->post('admin/portal/partidos/(:num)/mantener', 'PlayerPortalAdmin::keepMatchManually/$1', ['filter' => 'csrf']);
    $routes->post('admin/portal/partidos/(:num)/cancelar', 'PlayerPortalAdmin::cancelMatchAutomatically/$1', ['filter' => 'csrf']);
    $routes->get('admin/portal/partidos/(:num)/asistencia', 'PlayerPortalAdmin::attendance/$1');
    $routes->post('admin/portal/partidos/(:num)/asistencia', 'PlayerPortalAdmin::saveAttendance/$1', ['filter' => 'csrf']);
    $routes->get('admin/portal/partidos/(:num)/chat', 'PlayerPortalAdmin::matchChat/$1');
    $routes->get('admin/portal/partidos/(:num)/chat/json', 'PlayerPortalAdmin::matchChatJson/$1');
    $routes->post('admin/portal/partidos/(:num)/chat', 'PlayerPortalAdmin::sendMatchChat/$1', ['filter' => 'csrf']);
    $routes->post('admin/portal/partidos/(:num)/chat/(:num)/fijar', 'PlayerPortalAdmin::pinChatMessage/$1/$2', ['filter' => 'csrf']);
    $routes->post('admin/portal/partidos/(:num)/chat/(:num)/desfijar', 'PlayerPortalAdmin::unpinChatMessage/$1/$2', ['filter' => 'csrf']);
    $routes->post('admin/portal/partidos/(:num)/chat/(:num)/eliminar', 'PlayerPortalAdmin::deleteChatMessage/$1/$2', ['filter' => 'csrf']);
    $routes->get('admin/portal/partidos/(:num)/pagos', 'PlayerPortalAdmin::participantPayments/$1');
    $routes->get('admin/portal/partidos/crear', 'PlayerPortalAdmin::createMatch');
    $routes->post('admin/portal/partidos/(:num)/pagos/(:num)', 'PlayerPortalAdmin::recordParticipantPayment/$1/$2', ['filter' => 'csrf']);
    $routes->get('admin/carrusel', 'PlayerCarouselAdmin::index');
    $routes->post('admin/carrusel/subir', 'PlayerCarouselAdmin::upload', ['filter' => 'csrf']);
    $routes->post('admin/carrusel/alternar/(:num)', 'PlayerCarouselAdmin::toggle/$1', ['filter' => 'csrf']);
    $routes->post('admin/carrusel/eliminar/(:num)', 'PlayerCarouselAdmin::delete/$1', ['filter' => 'csrf']);
    $routes->post('saveField', 'Superadmin::saveField');
    $routes->post('editField/(:any)', 'Superadmin::editField/$1');
    $routes->post('saveService', 'Superadmin::saveService');
    $routes->post('editService/(:any)', 'Superadmin::editService/$1');
    $routes->post('getActiveBookings', 'Superadmin::getActiveBookings');
    $routes->post('getPendingBookingSlots', 'Superadmin::getPendingBookingSlots');
    $routes->post('getAnnulledBookings', 'Superadmin::getAnnulledBookings');
    $routes->post('getBookingIssues', 'Superadmin::getBookingIssues');
    $routes->post('checkCancelReservations', 'Superadmin::checkCancelReservations');
    $routes->post('saveCancelReservations', 'Superadmin::saveCancelReservations');
    $routes->post('updateCancelReservation', 'Superadmin::updateCancelReservation');
    $routes->post('getCancelReservations', 'Superadmin::getCancelReservations');
    $routes->post('deleteCancelReservation', 'Superadmin::deleteCancelReservation');
    $routes->post('saveConfigGeneral', 'Superadmin::saveConfigGeneral');
    $routes->post('updateDatabase', 'Superadmin::updateDatabase', ['filter' => 'csrf']);
    $routes->post('getAdminLogs', 'Superadmin::getAdminLogs');
    $routes->post('deleteUser/(:any)', 'Superadmin::deleteUser/$1');

    // Rutas exclusivas del administrador para cargar y editar clientes.
    $routes->get('admin/clientes/nuevo', 'Customers::adminRegisterWindow');
    $routes->post('admin/clientes/nuevo', 'Customers::adminRegisterAjax');
    $routes->get('admin/clientes/(:num)/editar', 'Customers::adminEditWindow/$1');
    $routes->post('admin/clientes/(:num)/editar', 'Customers::adminEditAjax/$1');

    $routes->post('saveTime', 'Time::saveTime');
    $routes->get('getTime', 'Time::getTime');

    $routes->post('confirmMP', 'Bookings::confirmMP');

    $routes->post('completePayment/(:any)', 'Bookings::completePayment/$1');
    $routes->post('getReports', 'Bookings::getReports');
    $routes->post('getMpPayments', 'Bookings::getMpPayments');
    $routes->get('getBookingAudit/(:any)', 'Bookings::getBookingAudit/$1');
    $routes->post('cancelBooking', 'Bookings::cancelBooking');
    $routes->post('editBooking', 'Bookings::editBooking');
    $routes->post('saveAdminBooking', 'Bookings::saveAdminBooking');
    $routes->get('generateReportPdf/(:any)/(:any)/(:any)', 'Bookings::generateReportPdf/$1/$2/$3');
    $routes->get('generatePaymentsReportPdf/(:any)/(:any)', 'Bookings::generatePaymentsReportPdf/$1/$2');

    $routes->post('saveRate', 'Rate::saveRate');
    $routes->get('getRateHistory', 'Rate::getRateHistory');

    $routes->post('saveOfferRate', 'Offers::saveOfferRate');

    $routes->group('customers', function ($routes) {
        $routes->get('deleteCustomer/(:any)', 'Customers::delete/$1');
        $routes->post('editCustomer', 'Customers::edit');
        $routes->post('editCustomerAjax', 'Customers::editAjax');
        $routes->get('editWindow/(:any)', 'Customers::editWindow/$1');
        $routes->get('getCustomer/(:any)', 'Customers::getCustomer/$1');
        $routes->get('getCustomers', 'Customers::getCustomers');
        $routes->get('getCustomersWithOffer', 'Customers::getCustomersWithOffer');
        $routes->post('setOfferTrue', 'Customers::setOfferTrue');
        $routes->post('setOfferFalse', 'Customers::setOfferFalse');
    });
});


/*
 * --------------------------------------------------------------------
 * Additional Routing
 * --------------------------------------------------------------------
 *
 * There will often be times that you need additional routing and you
 * need it to be able to override any defaults in this file. Environment
 * based routes is one such time. require() additional route files here
 * to make that happen.
 *
 * You will have access to the $routes object within that file without
 * needing to reload it.
 */
if (is_file(APPPATH . 'Config/' . ENVIRONMENT . '/Routes.php')) {
    require APPPATH . 'Config/' . ENVIRONMENT . '/Routes.php';
}
