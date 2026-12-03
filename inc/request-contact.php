<?php
/**
 * Desactivado (2026-12): era un relay de correo abierto. Enviaba mail() al
 * destinatario y con el texto que llegaran por POST, sin autenticacion.
 * Ningun JS del plugin lo usa: el formulario de contacto (js/dgt-contact.js)
 * va por admin-ajax.php. Se deja el archivo como stub para que un deploy que
 * solo reemplaza archivos no conserve la version vieja en el servidor.
 */
http_response_code(410);
header('Content-Type: application/json; charset=utf-8');
echo json_encode(array('message_response' => false));
exit;
