<?php
/**
 * Stand-ins for the WHMCS pieces the module touches: the WHMCS constant and
 * logModuleCall(), which records each call for the assertions.
 */

define('WHMCS', true);

$GLOBALS['whmcs_stub_log'] = array();

function logModuleCall($module, $action, $requestString, $responseData, $processedData = '', $replaceVars = array())
{
    $GLOBALS['whmcs_stub_log'][] = array(
        'module' => $module,
        'action' => $action,
        'request' => $requestString,
        'response' => $responseData,
        'processed' => $processedData,
        'replaceVars' => $replaceVars,
    );
}

function whmcs_stub_log()
{
    return $GLOBALS['whmcs_stub_log'];
}

function whmcs_stub_reset()
{
    $GLOBALS['whmcs_stub_log'] = array();
}
