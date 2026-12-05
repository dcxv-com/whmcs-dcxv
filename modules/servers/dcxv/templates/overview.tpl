{* DCXV cloud VPS: status and actions. Every action posts with the WHMCS CSRF token. *}
{if $error}
  <div class="alert alert-info">{$error|escape}</div>
{elseif $server}
  <table class="table table-condensed">
    <tr><th>Status</th><td>{$server.power|escape}{if $server.progress} ({$server.progress|escape}){/if}</td></tr>
    <tr><th>Hostname</th><td>{$server.hostname|escape}</td></tr>
    <tr><th>IP</th><td>{foreach $server.ips as $row}{$row.ip|escape}{if $row.ptr} ({$row.ptr|escape}){/if}<br>{foreachelse}{$server.ip|escape}{/foreach}</td></tr>
    <tr><th>Resources</th><td>{$server.cores|escape} vCPU / {$server.ram|escape} GB RAM / {$server.hdd|escape} GB disk</td></tr>
    <tr><th>Login</th><td>{$server.login|escape}</td></tr>
    {if $server.pass}<tr><th>Password</th><td><details><summary>show</summary><code>{$server.pass|escape}</code></details></td></tr>{/if}
  </table>

  {if $active}
    {foreach $actions as $fn => $label}
      <form method="post" action="clientarea.php?action=productdetails&amp;id={$serviceid}" style="display:inline">
        <input type="hidden" name="token" value="{$token}">
        <input type="hidden" name="modop" value="custom">
        <input type="hidden" name="a" value="{$fn}">
        <button type="submit" class="btn btn-default">{$label}</button>
      </form>
    {/foreach}

    <h4>Reverse DNS</h4>
    <form method="post" action="clientarea.php?action=productdetails&amp;id={$serviceid}" class="form-inline">
      <input type="hidden" name="token" value="{$token}">
      <input type="hidden" name="modop" value="custom">
      <input type="hidden" name="a" value="cPtr">
      <select name="ip" class="form-control">
        {foreach $server.ips as $row}<option value="{$row.ip|escape}">{$row.ip|escape}</option>{foreachelse}<option value="{$server.ip|escape}">{$server.ip|escape}</option>{/foreach}
      </select>
      <input type="text" name="ptr" class="form-control" maxlength="253" placeholder="mail.example.com" required>
      <button type="submit" class="btn btn-default">Set rDNS</button>
    </form>

    <h4>Reinstall OS</h4>
    <form method="post" action="clientarea.php?action=productdetails&amp;id={$serviceid}" class="form-inline">
      <input type="hidden" name="token" value="{$token}">
      <input type="hidden" name="modop" value="custom">
      <input type="hidden" name="a" value="cReinstall">
      <select name="oid" class="form-control">
        {foreach $osList as $oid => $name}<option value="{$oid|escape}">{$name|escape}</option>{/foreach}
      </select>
      <label><input type="checkbox" name="confirm" value="1" required> erase all data on the server</label>
      <button type="submit" class="btn btn-danger">Reinstall</button>
    </form>
  {/if}
{/if}
