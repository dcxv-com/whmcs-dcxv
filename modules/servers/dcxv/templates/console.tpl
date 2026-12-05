{* One-time link, about 60 s. The DCXV console gate refuses a click from another site (Sec-Fetch-Site: cross-site), so it is pasted, not linked. *}
<div class="alert alert-info">
  <p>Copy this link and paste it into the address bar of a new browser tab within a minute:</p>
  <input type="text" class="form-control" readonly value="{$consoleUrl|escape}" onclick="this.select()">
  <p>The link works once. Request a new one if it expires.</p>
</div>
