<?php
// shows message
function renderDeleteMessage($messages)
{
    $html = '';
    foreach ($messages as $key => $value) {
        if (isset($_REQUEST['msgDelete']) && $_REQUEST['msgDelete'] == $value['value']) {
            $role = ($value['type'] === 'error') ? 'alert' : 'status';
            $html .= "<span id='successMsg' role='{$role}' class='{$value['type']} stic-msg'>{$value['msg']}</span>";
        }
    }
    return $html;
}
