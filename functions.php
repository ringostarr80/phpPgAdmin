<?php

    /**
     * Manage functions in a database
     *
     * $Id: functions.php,v 1.78 2008/01/08 22:50:29 xzilla Exp $
     */

    require_once __DIR__ . DIRECTORY_SEPARATOR . 'autoload.php';

// The list of the functions, their properties, the form that creates one and the Functions node of the browser tree
// come from src/. Altering a function is still the legacy code below.
$requestedAction = PhpPgAdmin\Infrastructure\Http\RequestParameter::getString('action') ?? '';

if ($requestedAction === 'tree') {
    // The browser tree loads the Functions node of a schema from here (see PhpPgAdmin\Api\Schemas\Tree).
    (new PhpPgAdmin\Api\Functions\Tree())->outputXmlTree();
    exit;
}

if ($requestedAction === 'properties') {
    echo (new PhpPgAdmin\Website\FunctionProperties())->buildHtmlString();
    exit;
}

// The form posts to its own URL. A post of the legacy form to save_create, whose arguments it cannot read, shows the
// list.
if ($requestedAction === 'create') {
    echo (new PhpPgAdmin\Website\CreateFunction())->buildHtmlString();
    exit;
}

if (!in_array($requestedAction, array('edit', 'save_edit'), true)) {
    echo (new PhpPgAdmin\Website\Functions())->buildHtmlString();
    exit;
}

// Holds what the legacy code writes, so that redirectToPage() can still lead to the pages from src/. Before
// libraries/lib.inc.php, which writes its notices when PHP shows them.
ob_start();

    // Include application functions
    include_once('./libraries/lib.inc.php');

    $action = (isset($_REQUEST['action'])) ? $_REQUEST['action'] : '';
if (!isset($msg)) {
    $msg = '';
}

    /**
     * Function to save after editing a function
     */
function doSaveEdit()
{
    global $data, $lang, $misc;

    $fnlang = strtolower($_POST['original_lang']);

    if ($fnlang == 'c') {
        $def = array($_POST['formObjectFile'], $_POST['formLinkSymbol']);
    } elseif ($fnlang == 'internal') {
        $def = $_POST['formLinkSymbol'];
    } else {
        $def = $_POST['formDefinition'];
    }
    if (!$data->hasFunctionAlterSchema()) {
        $_POST['formFuncSchema'] = '';
    }

    $status = $data->setFunction(
        $_POST['function_oid'],
        $_POST['original_function'],
        $_POST['formFunction'],
        $_POST['original_arguments'],
        $_POST['original_returns'],
        $def,
        $_POST['original_lang'],
        $_POST['formProperties'],
        isset($_POST['original_setof']),
        $_POST['original_owner'],
        $_POST['formFuncOwn'],
        $_POST['original_schema'],
        $_POST['formFuncSchema'],
        isset($_POST['formCost']) ? $_POST['formCost'] : null,
        isset($_POST['formRows']) ? $_POST['formRows'] : 0,
        $_POST['formComment']
    );

    if ($status == 0) {
        // If function has had schema altered, need to change to the new schema
        // and reload the browser frame.
        if (!empty($_POST['formFuncSchema']) && ($_POST['formFuncSchema'] != $_POST['original_schema'])) {
            // Jump them to the new function schema
            $misc->setCurrentSchema($_POST['formFuncSchema']);
            // Force a browser reload, which the properties do after the redirect.
            PhpPgAdmin\Session::requestBrowserReload();
        }
        redirectToProperties($lang['strfunctionupdated']);
    } else {
        doEdit($lang['strfunctionupdatedbad']);
    }
}

    /**
     * Function to allow editing of a Function
     */
function doEdit($msg = '')
{
    global $data, $misc;
    global $lang;
    $misc->printTrail('function');
    $misc->printTitle($lang['stralter'], 'pg.function.alter');
    $misc->printMsg($msg);

    $fndata = $data->getFunction($_REQUEST['function_oid']);

    if ($fndata->recordCount() > 0) {
        $fndata->fields['proretset'] = $data->phpBool($fndata->fields['proretset']);

        // Initialise variables
        if (!isset($_POST['formDefinition'])) {
            $_POST['formDefinition'] = $fndata->fields['prosrc'];
        }
        if (!isset($_POST['formProperties'])) {
            $_POST['formProperties'] = $data->getFunctionProperties($fndata->fields);
        }
        if (!isset($_POST['formFunction'])) {
            $_POST['formFunction'] = $fndata->fields['proname'];
        }
        if (!isset($_POST['formComment'])) {
            $_POST['formComment'] = $fndata->fields['procomment'];
        }
        if (!isset($_POST['formObjectFile'])) {
            $_POST['formObjectFile'] = $fndata->fields['probin'];
        }
        if (!isset($_POST['formLinkSymbol'])) {
            $_POST['formLinkSymbol'] = $fndata->fields['prosrc'];
        }
        if (!isset($_POST['formFuncOwn'])) {
            $_POST['formFuncOwn'] = $fndata->fields['proowner'];
        }
        if (!isset($_POST['formFuncSchema'])) {
            $_POST['formFuncSchema'] = $fndata->fields['proschema'];
        }

        if ($data->hasFunctionCosting()) {
            if (!isset($_POST['formCost'])) {
                $_POST['formCost'] = $fndata->fields['procost'];
            }
            if (!isset($_POST['formRows'])) {
                $_POST['formRows'] = $fndata->fields['prorows'];
            }
        }

        // Deal with named parameters
        if ($data->hasNamedParams()) {
            if (isset($fndata->fields['proallarguments'])) {
                $args_arr = $data->phpArray($fndata->fields['proallarguments']);
            } else {
                $args_arr = explode(', ', $fndata->fields['proarguments']);
            }
            $names_arr = $data->phpArray($fndata->fields['proargnames']);
            $modes_arr = $data->phpArray($fndata->fields['proargmodes']);
            $args = '';
            $i = 0;
            for ($i = 0; $i < sizeof($args_arr); $i++) {
                if ($i != 0) {
                    $args .= ', ';
                }
                if (isset($modes_arr[$i])) {
                    switch ($modes_arr[$i]) {
                        case 'i':
                                $args .= " IN ";
                            break;
                        case 'o':
                                $args .= " OUT ";
                            break;
                        case 'b':
                                $args .= " INOUT ";
                            break;
                        case 'v':
                                $args .= " VARIADIC ";
                            break;
                        case 't':
                                $args .= " TABLE ";
                            break;
                    }
                }
                if (isset($names_arr[$i]) && $names_arr[$i] != '') {
                    $names_arr[$i] = $data->fieldClean($names_arr[$i]);
                    $args .= '"' . $names_arr[$i] . '" ';
                }
                $args .= $args_arr[$i];
            }
        } else {
            $args = $fndata->fields['proarguments'];
        }

        $func_full = $fndata->fields['proname'] . "(" . $fndata->fields['proarguments'] . ")";
        echo "<form action=\"functions.php\" method=\"post\">\n";
        echo "<table style=\"width: 90%\">\n";
        echo "<tr>\n";
        echo "<th class=\"data required\">{$lang['strschema']}</th>\n";
        echo "<th class=\"data required\">{$lang['strfunction']}</th>\n";
        echo "<th class=\"data\">{$lang['strarguments']}</th>\n";
        echo "<th class=\"data required\">{$lang['strreturns']}</th>\n";
        echo "<th class=\"data required\">{$lang['strproglanguage']}</th>\n";
        echo "</tr>\n";

        echo "<tr>\n";
        echo "<td class=\"data1\">";
        echo "<input type=\"hidden\" name=\"original_schema\" value=\"", htmlspecialchars($fndata->fields['proschema']),"\" />\n";
        if ($data->hasFunctionAlterSchema()) {
            $schemas = $data->getSchemas();
            echo "<select name=\"formFuncSchema\">";
            while (!$schemas->EOF) {
                $schema = $schemas->fields['nspname'];
                echo "<option value=\"", htmlspecialchars($schema), "\"",
                    ($schema == $_POST['formFuncSchema']) ? ' selected="selected"' : '', ">", htmlspecialchars($schema), "</option>\n";
                $schemas->moveNext();
            }
            echo "</select>\n";
        } else {
            echo $fndata->fields['proschema'];
        }
        echo "</td>\n";
        echo "<td class=\"data1\">";
        echo "<input type=\"hidden\" name=\"original_function\" value=\"", htmlspecialchars($fndata->fields['proname']),"\" />\n";
        echo "<input name=\"formFunction\" style=\"width: 100%\" maxlength=\"{$data->maxNameLen}\" value=\"", htmlspecialchars($_POST['formFunction']), "\" />";
        echo "</td>\n";

        echo "<td class=\"data1\">", $misc->printVal($args), "\n";
        echo "<input type=\"hidden\" name=\"original_arguments\" value=\"",htmlspecialchars($args),"\" />\n";
        echo "</td>\n";

        echo "<td class=\"data1\">";
        if ($fndata->fields['proretset']) {
            echo "setof ";
        }
        echo $misc->printVal($fndata->fields['proresult']), "\n";
        echo "<input type=\"hidden\" name=\"original_returns\" value=\"", htmlspecialchars($fndata->fields['proresult']), "\" />\n";
        if ($fndata->fields['proretset']) {
            echo "<input type=\"hidden\" name=\"original_setof\" value=\"yes\" />\n";
        }
        echo "</td>\n";

        echo "<td class=\"data1\">", $misc->printVal($fndata->fields['prolanguage']), "\n";
        echo "<input type=\"hidden\" name=\"original_lang\" value=\"", htmlspecialchars($fndata->fields['prolanguage']), "\" />\n";
        echo "</td>\n";
        echo "</tr>\n";

        $fnlang = strtolower($fndata->fields['prolanguage']);
        if ($fnlang == 'c') {
            echo "<tr><th class=\"data required\" colspan=\"2\">{$lang['strobjectfile']}</th>\n";
            echo "<th class=\"data\" colspan=\"2\">{$lang['strlinksymbol']}</th></tr>\n";
            echo "<tr><td class=\"data1\" colspan=\"2\"><input type=\"text\" name=\"formObjectFile\" style=\"width:100%\" value=\"",
                htmlspecialchars($_POST['formObjectFile']), "\" /></td>\n";
            echo "<td class=\"data1\" colspan=\"2\"><input type=\"text\" name=\"formLinkSymbol\" style=\"width:100%\" value=\"",
                htmlspecialchars($_POST['formLinkSymbol']), "\" /></td></tr>\n";
        } elseif ($fnlang == 'internal') {
            echo "<tr><th class=\"data\" colspan=\"5\">{$lang['strlinksymbol']}</th></tr>\n";
            echo "<tr><td class=\"data1\" colspan=\"5\"><input type=\"text\" name=\"formLinkSymbol\" style=\"width:100%\" value=\"",
                htmlspecialchars($_POST['formLinkSymbol']), "\" /></td></tr>\n";
        } else {
            echo "<tr><th class=\"data required\" colspan=\"5\">{$lang['strdefinition']}</th></tr>\n";
            echo "<tr><td class=\"data1\" colspan=\"5\"><textarea style=\"width:100%;\" rows=\"20\" cols=\"50\" name=\"formDefinition\">",
                htmlspecialchars($_POST['formDefinition']), "</textarea></td></tr>\n";
        }

        // Display function comment
        echo "<tr><th class=\"data\" colspan=\"5\">{$lang['strcomment']}</th></tr>\n";
        echo "<tr><td class=\"data1\" colspan=\"5\"><textarea style=\"width:100%;\" name=\"formComment\" rows=\"3\" cols=\"50\">",
            htmlspecialchars($_POST['formComment']), "</textarea></td></tr>\n";

        // Display function cost options
        if ($data->hasFunctionCosting()) {
            echo "<tr><th class=\"data required\" colspan=\"5\">{$lang['strfunctioncosting']}</th></tr>\n";
            echo "<td class=\"data1\" colspan=\"2\">{$lang['strexecutioncost']}: <input name=\"formCost\" size=\"16\" value=\"" .
                htmlspecialchars($_POST['formCost']) . "\" /></td>";
            echo "<td class=\"data1\" colspan=\"2\">{$lang['strresultrows']}: <input name=\"formRows\" size=\"16\" value=\"",
                htmlspecialchars($_POST['formRows']) ,"\"", (!$fndata->fields['proretset']) ? 'disabled' : '', "/></td>";
        }

        // Display function properties
        if (is_array($data->funcprops) && sizeof($data->funcprops) > 0) {
            echo "<tr><th class=\"data\" colspan=\"5\">{$lang['strproperties']}</th></tr>\n";
            echo "<tr><td class=\"data1\" colspan=\"5\">\n";
            $i = 0;
            foreach ($data->funcprops as $k => $v) {
                echo "<select name=\"formProperties[{$i}]\">\n";
                foreach ($v as $p) {
                    echo "<option value=\"", htmlspecialchars($p), "\"",
                        ($p == $_POST['formProperties'][$i]) ? ' selected="selected"' : '',
                        ">", $misc->printVal($p), "</option>\n";
                }
                echo "</select><br />\n";
                $i++;
            }
            echo "</td></tr>\n";
        }

        // function owner
        if ($data->hasFunctionAlterOwner()) {
            $users = $data->getUsers();
            echo "<tr><td class=\"data1\" colspan=\"5\">{$lang['strowner']}: <select name=\"formFuncOwn\">";
            while (!$users->EOF) {
                $uname = $users->fields['usename'];
                echo "<option value=\"", htmlspecialchars($uname), "\"",
                    ($uname == $_POST['formFuncOwn']) ? ' selected="selected"' : '', ">", htmlspecialchars($uname), "</option>\n";
                $users->moveNext();
            }
            echo "</select>\n";
            echo "<input type=\"hidden\" name=\"original_owner\" value=\"", htmlspecialchars($fndata->fields['proowner']),"\" />\n";
            echo "</td></tr>\n";
        }
        echo "</table>\n";
        echo "<p><input type=\"hidden\" name=\"action\" value=\"save_edit\" />\n";
        echo "<input type=\"hidden\" name=\"function\" value=\"", htmlspecialchars($_REQUEST['function']), "\" />\n";
        echo "<input type=\"hidden\" name=\"function_oid\" value=\"", htmlspecialchars($_REQUEST['function_oid']), "\" />\n";
        echo $misc->form;
        echo "<input type=\"submit\" value=\"{$lang['stralter']}\" />\n";
        echo "<input type=\"submit\" name=\"cancel\" value=\"{$lang['strcancel']}\" /></p>\n";
        echo "</form>\n";
    } else {
        echo "<p>{$lang['strnodata']}</p>\n";
    }
}

    /**
     * Leads to a page of functions.php that comes from src/ (see the top of this file). Drops what this page has
     * written so far, which the output buffer holds.
     */
function redirectToPage($params)
{
    ob_end_clean();
    // With its own separator, as libraries/lib.inc.php sets &amp; for the URLs in the HTML.
    header('Location: functions.php?' . http_build_query($params, '', '&'));
    exit;
}

    /**
     * Leads to the list of the functions.
     */
function redirectToList($msg = '')
{
    if ($msg !== '') {
        PhpPgAdmin\Session::storeMessage($msg);
    }

    redirectToPage(array(
        'database' => $_REQUEST['database'],
        'schema' => $_REQUEST['schema'],
        'server' => $_REQUEST['server'],
        'subject' => 'schema',
    ));
}

    /**
     * Leads to the properties of the function that was altered.
     */
function redirectToProperties($msg)
{
    redirectToPage(array(
        'action' => 'properties',
        'database' => $_REQUEST['database'],
        'function' => $_POST['function'],
        'function_oid' => $_POST['function_oid'],
        'message' => $msg,
        // The new one, if the function moved to another schema (see doSaveEdit()).
        'schema' => $_REQUEST['schema'],
        'server' => $_REQUEST['server'],
        'subject' => 'function',
    ));
}

    $misc->printHeader($lang['strfunctions']);
    $misc->printBody();

switch ($action) {
    case 'save_edit':
        if (isset($_POST['cancel'])) {
            redirectToList();
        } else {
            doSaveEdit();
        }
        break;
    case 'edit':
        doEdit();
        break;
}

    $misc->printFooter();
