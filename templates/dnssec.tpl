<h2>DNSSEC Management &mdash; {$domain|escape}</h2>

{if $errorMessage}
    <div class="alert alert-danger" role="alert">
        {$errorMessage|escape}
    </div>
{/if}

{if $successMessage}
    <div class="alert alert-success" role="alert">
        {$successMessage|escape}
    </div>
{/if}

<div class="panel panel-default card mb-4">
    <div class="panel-heading card-header">
        <strong>Nameserver Mode:</strong>
        {if $nameserver_mode eq 'internal'}
            <span class="label label-info badge badge-info">Camoo Authoritative Nameservers (Internal)</span>
        {else}
            <span class="label label-default badge badge-secondary">External Nameservers</span>
        {/if}
    </div>
    <div class="panel-body card-body">
        {if $can_generate}
            <p>
                This .cm domain uses Camoo authoritative nameservers. Generate the DS record on Camoo's
                authoritative DNS service, wait until generation completes, and then publish it to the .cm registry.
            </p>
            <p>
                <strong>Generation Status:</strong>
                <code>{$generation_state|escape}</code>
            </p>

            {if $generation_state neq 'complete'}
                <form method="post" action="clientarea.php?action=domaindetails&amp;id={$domainid|intval}&amp;modop=custom&amp;a=ManageDnssec" class="d-inline-block">
                    <input type="hidden" name="dnssec_action" value="generate">
                    <button type="submit" class="btn btn-primary">Generate DS Record</button>
                </form>
            {/if}

            <a href="clientarea.php?action=domaindetails&amp;id={$domainid|intval}&amp;modop=custom&amp;a=ManageDnssec" class="btn btn-default btn-secondary">
                Refresh Status
            </a>

            {if $can_apply && $has_unapplied_records}
                <form method="post" action="clientarea.php?action=domaindetails&amp;id={$domainid|intval}&amp;modop=custom&amp;a=ManageDnssec" class="d-inline-block">
                    <input type="hidden" name="dnssec_action" value="apply">
                    <button type="submit" class="btn btn-success">Apply DS to .cm Registry</button>
                </form>
            {/if}
        {elseif $can_add_manual}
            <p>
                This .cm domain uses external nameservers. Enter the Delegation Signer (DS) record provided by your
                external DNS provider to publish it to the .cm registry.
            </p>
            <form method="post" action="clientarea.php?action=domaindetails&amp;id={$domainid|intval}&amp;modop=custom&amp;a=ManageDnssec">
                <input type="hidden" name="dnssec_action" value="add">
                <div class="row">
                    <div class="col-md-2 form-group">
                        <label for="camoo-key-tag">Key Tag</label>
                        <input type="number" id="camoo-key-tag" name="key_tag" class="form-control" min="1" max="65535" required>
                    </div>
                    <div class="col-md-3 form-group">
                        <label for="camoo-algorithm">Algorithm</label>
                        <select id="camoo-algorithm" name="algorithm" class="form-control" required>
                            {foreach from=$algorithms key=algId item=algLabel}
                                <option value="{$algId|intval}"{if $algId eq 13} selected{/if}>{$algLabel|escape}</option>
                            {/foreach}
                        </select>
                    </div>
                    <div class="col-md-3 form-group">
                        <label for="camoo-digest-type">Digest Type</label>
                        <select id="camoo-digest-type" name="digest_type" class="form-control" required>
                            {foreach from=$digest_types key=dtId item=dtLabel}
                                <option value="{$dtId|intval}"{if $dtId eq 2} selected{/if}>{$dtLabel|escape}</option>
                            {/foreach}
                        </select>
                    </div>
                    <div class="col-md-4 form-group">
                        <label for="camoo-digest">Digest (Hex)</label>
                        <input type="text" id="camoo-digest" name="digest" class="form-control" pattern="[A-Fa-f0-9\s]+" required>
                    </div>
                </div>
                <button type="submit" class="btn btn-primary">Add DS Record</button>
            </form>
        {/if}
    </div>
</div>

<h3>Configured DS Records</h3>
{if $records|@count gt 0}
    <div class="table-responsive">
        <table class="table table-striped table-bordered">
            <thead>
                <tr>
                    <th>ID</th>
                    <th>Key Tag</th>
                    <th>Algorithm</th>
                    <th>Digest Type</th>
                    <th>Digest</th>
                    <th>Source</th>
                    <th>Status</th>
                    <th>Action</th>
                </tr>
            </thead>
            <tbody>
                {foreach from=$records item=record}
                    <tr>
                        <td>{$record.id|intval}</td>
                        <td>{$record.key_tag|intval}</td>
                        <td>{$record.algorithm|intval}</td>
                        <td>{$record.digest_type|intval}</td>
                        <td style="word-break: break-all;"><code>{$record.digest|escape}</code></td>
                        <td>{$record.source|escape}</td>
                        <td>{$record.status|escape}</td>
                        <td>
                            <form method="post" action="clientarea.php?action=domaindetails&amp;id={$domainid|intval}&amp;modop=custom&amp;a=ManageDnssec">
                                <input type="hidden" name="dnssec_action" value="delete">
                                <input type="hidden" name="ds_id" value="{$record.id|intval}">
                                <button type="submit" class="btn btn-danger btn-xs btn-sm">Delete</button>
                            </form>
                        </td>
                    </tr>
                {/foreach}
            </tbody>
        </table>
    </div>
{else}
    <div class="alert alert-info">No DS records are currently configured for {$domain|escape}.</div>
{/if}

<p>
    <a href="clientarea.php?action=domaindetails&amp;id={$domainid|intval}" class="btn btn-default btn-secondary">
        &laquo; Back to Domain Overview
    </a>
</p>
