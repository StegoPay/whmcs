<?php
function getGatewayVariables($module)
{
    return json_decode(file_get_contents(getenv('E2E_PARAMS')), true) + ['type' => 'Invoices', 'name' => 'Cryptocurrency',
        'paymentmethod' => $module, 'systemurl' => getenv('E2E_SYSTEMURL')];
}
function logTransaction($gateway, $data, $status)
{
    WHMCS\Database\Capsule::table('tblgatewaylog')->insert(['gateway' => $gateway, 'data' => json_encode($data), 'result' => $status]);
}
