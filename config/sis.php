<?php

return [

    /*
    |--------------------------------------------------------------------------
    | API del SIS (ERP)
    |--------------------------------------------------------------------------
    |
    | Se usa para recepción de mercadería y transferencias entre depósitos.
    | El token y la sesión se envían en los headers Authorization y Session.
    | El token se fija en `.env` con `SIS_API_TOKEN` (no se guarda en el código).
    |
    */

    'url' => env('SIS_API_URL', 'http://10.0.0.45:8000'),

    'token' => env('SIS_API_TOKEN'),

    'empresa' => env('SIS_EMPRESA'),

    // Credenciales fijas sólo como respaldo: por defecto se usa el
    // usuario ERP que tiene la sesión abierta en la aplicación.
    'username' => env('SIS_API_USER'),

    'password' => env('SIS_API_PASSWORD'),

    // Segundos de espera por llamada. Con comprobantes de muchos artículos
    // el guardado (paso 3) puede tardar más de 20 s y cortarse.
    'timeout' => (int) env('SIS_API_TIMEOUT', 60),

    'session_cache' => env('SIS_SESSION_CACHE', 'sis.api.session'),

    /*
    |--------------------------------------------------------------------------
    | Guardado directo de recepciones
    |--------------------------------------------------------------------------
    |
    | true  → la recepción se escribe directo en la base del ERP
    |         (stkmov + stkmovart + stksaldos) desde la aplicación, sin
    |         pasar por el `paso3` de la API del ERP.
    | false → (por defecto) se usa el `paso3` de la API como hasta ahora.
    |
    | Motivo: el `paso3` valida el duplicado por centro emisor + número +
    | tipo de movimiento SIN mirar la cuenta y rechaza un número que ya
    | tiene una recepción de otro proveedor, mientras que la pantalla del
    | ERP sí lo permite.
    |
    | Activar SÓLO después de validar con una carga de prueba (ver la
    | sección "Guardado directo" del README): toca tablas del ERP.
    |
    */

    'guardado_directo' => (bool) env('SIS_GUARDADO_DIRECTO', false),

];
