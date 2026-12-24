<?php
/**
 * Shared Campaign Goals / Events Builder Partial
 * Expected optional vars:
 * - $evBuilderIsEventBased (bool|int)
 * - $evBuilderEvents (array)
 * - $evBuilderCurrencySym (string)
 * - $evBuilderPostbackToken (string|null)
 */
if (!defined('APP_INIT')) {
    die('Direct access not allowed');
}

$evIsBased   = !empty($evBuilderIsEventBased) ? 1 : 0;
$evRows      = !empty($evBuilderEvents) && is_array($evBuilderEvents) ? array_values($evBuilderEvents) : [];
$evCurrSym   = $evBuilderCurrencySym ?? '$';
$evPbToken   = $evBuilderPostbackToken ?? '';

if (empty($evRows)) {
    $evRows = [
        [
            'event_label' => 'App Install',
            'event_name'  => 'install',
            'revenue'     => '',
            'payout'      => '',
            'status'      => 'active',
            'is_default'  => 1,
        ]
    ];
}

$defaultIdx = 0;
foreach ($evRows as $i => $r) {
    if (!empty($r['is_default'])) {
        $defaultIdx = $i;
        break;
    }
}
?>
<div class="card border mb-4" style="border-radius: 10px; background: #f8fafc;">
    <div class="card-body p-3">
        <div class="d-flex flex-wrap justify-content-between align-items-center mb-2">
            <div>
                <label class="font-weight-bold text-dark mb-0">
                    <i class="fas fa-flag-checkered text-primary mr-1"></i> Campaign Conversion Mode
                </label>
                <small class="d-block text-muted">Choose whether this campaign pays on a single conversion or multiple event goals.</small>
            </div>
            <div class="btn-group btn-group-toggle mt-2 mt-md-0" data-toggle="buttons">
                <label class="btn btn-outline-primary font-weight-bold <?php echo $evIsBased === 0 ? 'active' : ''; ?>" id="lblModeStandard">
                    <input type="radio" name="is_event_based" id="modeStandard" value="0" <?php echo $evIsBased === 0 ? 'checked' : ''; ?>>
                    <i class="fas fa-bullseye mr-1"></i> Standard (Single Conversion)
                </label>
                <label class="btn btn-outline-primary font-weight-bold <?php echo $evIsBased === 1 ? 'active' : ''; ?>" id="lblModeEvent">
                    <input type="radio" name="is_event_based" id="modeEventBased" value="1" <?php echo $evIsBased === 1 ? 'checked' : ''; ?>>
                    <i class="fas fa-layer-group mr-1"></i> Event-Based (Multi-Goal)
                </label>
            </div>
        </div>

        <div id="offerEventsSection" class="mt-3 pt-3 border-top" style="<?php echo $evIsBased === 1 ? '' : 'display:none;'; ?>">
            <div class="d-flex flex-wrap justify-content-between align-items-center mb-2">
                <div>
                    <strong class="text-primary"><i class="fas fa-tasks mr-1"></i> Event Goals &amp; Event-Wise Payouts</strong>
                    <small class="d-block text-muted">Advertiser fires <code>&amp;event=EVENT_TOKEN</code> in the postback URL. Affiliates receive each goal's payout (or their event-wise override).</small>
                </div>
                <div class="mt-2 mt-md-0">
                    <button type="button" class="btn btn-xs btn-outline-secondary mr-1" onclick="applyEventPreset('install_ftd')">+ Install &amp; FTD</button>
                    <button type="button" class="btn btn-xs btn-outline-secondary mr-1" onclick="applyEventPreset('signup_kyc_dep')">+ Signup, KYC &amp; Deposit</button>
                    <button type="button" class="btn btn-sm btn-primary font-weight-bold" onclick="addOfferEventRow()">
                        <i class="fas fa-plus mr-1"></i> Add Goal / Event
                    </button>
                </div>
            </div>

            <div class="table-responsive bg-white rounded border">
                <table class="table table-sm align-middle mb-0" id="offerEventsTable">
                    <thead class="thead-light">
                        <tr>
                            <th style="width: 65px;" class="text-center" title="Default event if &amp;event= is omitted">Default</th>
                            <th>Goal Label *</th>
                            <th>Event Token (<code>&amp;event=</code>) *</th>
                            <th style="width: 135px;">Revenue (<span class="ev-curr-sym"><?php echo htmlspecialchars($evCurrSym); ?></span>) *</th>
                            <th style="width: 135px;">Payout (<span class="ev-curr-sym"><?php echo htmlspecialchars($evCurrSym); ?></span>) *</th>
                            <th style="width: 110px;">Status</th>
                            <?php if ($evPbToken !== ''): ?>
                            <th style="width: 90px;" class="text-center">Postback</th>
                            <?php endif; ?>
                            <th style="width: 50px;" class="text-center">Del</th>
                        </tr>
                    </thead>
                    <tbody id="offerEventsTbody">
                        <?php foreach ($evRows as $idx => $ev): ?>
                        <tr class="offer-event-row">
                            <td class="text-center">
                                <input type="radio" name="event_default" value="<?php echo $idx; ?>" <?php echo ($idx === $defaultIdx) ? 'checked' : ''; ?>>
                            </td>
                            <td>
                                <input type="text" name="event_label[]" class="form-control form-control-sm ev-label-input" placeholder="e.g. First Deposit" value="<?php echo htmlspecialchars($ev['event_label'] ?? ''); ?>">
                            </td>
                            <td>
                                <input type="text" name="event_name[]" class="form-control form-control-sm ev-slug-input" placeholder="e.g. ftd" value="<?php echo htmlspecialchars($ev['event_name'] ?? ''); ?>" data-manual="<?php echo !empty($ev['event_name']) ? '1' : '0'; ?>">
                            </td>
                            <td>
                                <input type="number" step="0.01" min="0" name="event_revenue[]" class="form-control form-control-sm ev-rev-input" placeholder="20.00" value="<?php echo htmlspecialchars((string)($ev['revenue'] ?? '')); ?>">
                            </td>
                            <td>
                                <input type="number" step="0.01" min="0" name="event_payout[]" class="form-control form-control-sm ev-pay-input" placeholder="12.00" value="<?php echo htmlspecialchars((string)($ev['payout'] ?? '')); ?>">
                            </td>
                            <td>
                                <?php $evSt = strtolower((string)($ev['status'] ?? 'active')); ?>
                                <select name="event_status[]" class="form-control form-control-sm">
                                    <option value="active" <?php echo ($evSt === 'active') ? 'selected' : ''; ?>>Active</option>
                                    <option value="paused" <?php echo ($evSt === 'paused') ? 'selected' : ''; ?>>Paused</option>
                                </select>
                            </td>
                            <?php if ($evPbToken !== ''): ?>
                            <td class="text-center">
                                <button type="button" class="btn btn-xs btn-outline-info font-weight-bold" onclick="copyEventPostbackUrl(this)" title="Copy S2S Postback URL for this event">
                                    <i class="fas fa-copy"></i> URL
                                </button>
                            </td>
                            <?php endif; ?>
                            <td class="text-center">
                                <button type="button" class="btn btn-xs btn-outline-danger" onclick="removeOfferEventRow(this)" title="Remove Event">
                                    <i class="fas fa-trash"></i>
                                </button>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>

            <?php if ($evPbToken !== ''): ?>
            <div class="mt-2 small text-muted">
                <strong>Event Postback Format:</strong>
                <code>https://offeronmedia.com/postback.php?token=<?php echo htmlspecialchars($evPbToken); ?>&amp;click_id={click_id}&amp;event=<strong>EVENT_TOKEN</strong></code>
            </div>
            <?php endif; ?>
        </div>
    </div>
</div>

<script>
(function() {
    var pbToken = <?php echo json_encode($evPbToken); ?>;
    var hasPbCol = pbToken !== '';

    function slugifyEvent(str) {
        return String(str || '')
            .toLowerCase()
            .trim()
            .replace(/\s+/g, '_')
            .replace(/[^a-z0-9_-]/g, '')
            .replace(/^[_-]+|[_-]+$/g, '')
            .substring(0, 100);
    }

    function reindexOfferEventRows() {
        var rows = document.querySelectorAll('#offerEventsTbody .offer-event-row');
        var anyChecked = false;
        rows.forEach(function(row, idx) {
            var radio = row.querySelector('input[type="radio"][name="event_default"]');
            if (radio) {
                radio.value = idx;
                if (radio.checked) anyChecked = true;
            }
        });
        if (!anyChecked && rows.length > 0) {
            var firstRadio = rows[0].querySelector('input[type="radio"][name="event_default"]');
            if (firstRadio) firstRadio.checked = true;
        }
    }

    window.isOfferEventBasedMode = function() {
        var checked = document.querySelector('input[name="is_event_based"]:checked');
        return checked && checked.value === '1';
    };

    window.toggleOfferEventModeUI = function() {
        var isEv = window.isOfferEventBasedMode();
        var sec = document.getElementById('offerEventsSection');
        if (sec) sec.style.display = isEv ? 'block' : 'none';

        var stdWrap = document.getElementById('standardPricingFields');
        if (stdWrap) {
            stdWrap.style.display = isEv ? 'none' : '';
            stdWrap.querySelectorAll('input, select').forEach(function(el) {
                if (isEv) {
                    if (el.hasAttribute('required')) {
                        el.setAttribute('data-was-req', '1');
                        el.removeAttribute('required');
                    }
                    el.disabled = true;
                } else {
                    el.disabled = false;
                    if (el.getAttribute('data-was-req') === '1') {
                        el.setAttribute('required', 'required');
                    }
                }
            });
        }

        var marginBox = document.getElementById('standardMarginBox');
        if (marginBox) {
            marginBox.style.display = isEv ? 'none' : '';
        }
    };

    window.addOfferEventRow = function(data) {
        data = data || {};
        var tbody = document.getElementById('offerEventsTbody');
        if (!tbody) return;
        var idx = tbody.querySelectorAll('.offer-event-row').length;
        var tr = document.createElement('tr');
        tr.className = 'offer-event-row';
        var esc = function(v) {
            return String(v || '').replace(/&/g, '&amp;').replace(/"/g, '&quot;').replace(/</g, '&lt;').replace(/>/g, '&gt;');
        };
        var pbCell = hasPbCol
            ? '<td class="text-center"><button type="button" class="btn btn-xs btn-outline-info font-weight-bold" onclick="copyEventPostbackUrl(this)" title="Copy S2S Postback URL for this event"><i class="fas fa-copy"></i> URL</button></td>'
            : '';

        tr.innerHTML =
            '<td class="text-center"><input type="radio" name="event_default" value="' + idx + '"' + (data.is_default ? ' checked' : '') + '></td>' +
            '<td><input type="text" name="event_label[]" class="form-control form-control-sm ev-label-input" placeholder="e.g. Purchase" value="' + esc(data.event_label) + '"></td>' +
            '<td><input type="text" name="event_name[]" class="form-control form-control-sm ev-slug-input" placeholder="e.g. purchase" value="' + esc(data.event_name) + '" data-manual="' + (data.event_name ? '1' : '0') + '"></td>' +
            '<td><input type="number" step="0.01" min="0" name="event_revenue[]" class="form-control form-control-sm ev-rev-input" placeholder="20.00" value="' + esc(data.revenue) + '"></td>' +
            '<td><input type="number" step="0.01" min="0" name="event_payout[]" class="form-control form-control-sm ev-pay-input" placeholder="12.00" value="' + esc(data.payout) + '"></td>' +
            '<td><select name="event_status[]" class="form-control form-control-sm"><option value="active"' + (data.status === 'paused' ? '' : ' selected') + '>Active</option><option value="paused"' + (data.status === 'paused' ? ' selected' : '') + '>Paused</option></select></td>' +
            pbCell +
            '<td class="text-center"><button type="button" class="btn btn-xs btn-outline-danger" onclick="removeOfferEventRow(this)" title="Remove Event"><i class="fas fa-trash"></i></button></td>';
        tbody.appendChild(tr);
        reindexOfferEventRows();
    };

    window.removeOfferEventRow = function(btn) {
        var tbody = document.getElementById('offerEventsTbody');
        if (!tbody) return;
        var rows = tbody.querySelectorAll('.offer-event-row');
        if (rows.length <= 1) {
            alert('At least one Goal / Event row is required in Event-Based mode.');
            return;
        }
        btn.closest('.offer-event-row').remove();
        reindexOfferEventRows();
    };

    window.applyEventPreset = function(preset) {
        var tbody = document.getElementById('offerEventsTbody');
        if (!tbody) return;
        tbody.innerHTML = '';
        if (preset === 'install_ftd') {
            addOfferEventRow({ event_label: 'App Install', event_name: 'install', revenue: '2.00', payout: '1.00', is_default: 1 });
            addOfferEventRow({ event_label: 'First Time Deposit', event_name: 'ftd', revenue: '30.00', payout: '20.00' });
        } else if (preset === 'signup_kyc_dep') {
            addOfferEventRow({ event_label: 'Signup', event_name: 'signup', revenue: '1.50', payout: '0.80', is_default: 1 });
            addOfferEventRow({ event_label: 'KYC Verified', event_name: 'kyc', revenue: '5.00', payout: '3.00' });
            addOfferEventRow({ event_label: 'Deposit', event_name: 'deposit', revenue: '25.00', payout: '15.00' });
        }
    };

    window.copyEventPostbackUrl = function(btn) {
        var row = btn.closest('.offer-event-row');
        var slug = slugifyEvent((row.querySelector('.ev-slug-input') || {}).value || '');
        if (!slug) {
            alert('Please enter an Event Token first.');
            return;
        }
        var url = 'https://offeronmedia.com/postback.php?token=' + encodeURIComponent(pbToken) + '&click_id={click_id}&event=' + encodeURIComponent(slug);
        if (navigator.clipboard && window.isSecureContext) {
            navigator.clipboard.writeText(url).then(function() { alert('Event postback URL copied:\n' + url); });
        } else {
            prompt('Copy Event Postback URL:', url);
        }
    };

    window.validateOfferEventsClient = function(payoutType) {
        if (!window.isOfferEventBasedMode()) return null;
        var rows = document.querySelectorAll('#offerEventsTbody .offer-event-row');
        if (!rows.length) return 'Please add at least one Goal / Event.';
        var seen = {};
        var validCount = 0;
        for (var i = 0; i < rows.length; i++) {
            var r = rows[i];
            var lbl = (r.querySelector('.ev-label-input').value || '').trim();
            var slugInput = r.querySelector('.ev-slug-input');
            var rawSlug = (slugInput.value || '').trim();
            var revRaw = (r.querySelector('.ev-rev-input').value || '').trim();
            var payRaw = (r.querySelector('.ev-pay-input').value || '').trim();

            // Skip completely blank trailing/unused rows (matching backend parse_posted_offer_events)
            if (!lbl && !rawSlug && !revRaw && !payRaw) {
                continue;
            }

            var slug = slugifyEvent(rawSlug || lbl);
            slugInput.value = slug;
            var rev = parseFloat(revRaw);
            var pay = payRaw === '' ? 0 : parseFloat(payRaw);
            if (!slug) return 'Event #' + (i + 1) + ': Goal Label or Event Token is required.';
            if (seen[slug]) return 'Duplicate Event Token "' + slug + '". Each goal must have a unique Event Token.';
            seen[slug] = true;
            if (isNaN(rev) || rev <= 0) return 'Event "' + (lbl || slug) + '": Revenue must be greater than 0.';
            if (isNaN(pay) || pay < 0) return 'Event "' + (lbl || slug) + '": Payout must be 0 or greater.';
            if (payoutType !== 'revshare' && pay > rev) return 'Event "' + (lbl || slug) + '": Payout cannot exceed Revenue.';
            if (payoutType === 'revshare' && pay > 100) return 'Event "' + (lbl || slug) + '": RevShare percentage cannot exceed 100%.';
            validCount++;
        }
        if (validCount === 0) return 'Please fill in at least one Goal / Event row.';
        return null;
    };

    document.addEventListener('change', function(e) {
        if (e.target && e.target.name === 'is_event_based') {
            window.toggleOfferEventModeUI();
        }
    });

    document.addEventListener('click', function(e) {
        if (e.target && e.target.closest && e.target.closest('#lblModeStandard, #lblModeEvent')) {
            setTimeout(window.toggleOfferEventModeUI, 0);
        }
    });

    document.addEventListener('input', function(e) {
        if (e.target && e.target.classList.contains('ev-label-input')) {
            var row = e.target.closest('.offer-event-row');
            var slugInput = row ? row.querySelector('.ev-slug-input') : null;
            if (slugInput && slugInput.getAttribute('data-manual') !== '1') {
                slugInput.value = slugifyEvent(e.target.value);
            }
        } else if (e.target && e.target.classList.contains('ev-slug-input')) {
            e.target.setAttribute('data-manual', e.target.value.trim() !== '' ? '1' : '0');
        }
    });

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', window.toggleOfferEventModeUI);
    } else {
        window.toggleOfferEventModeUI();
    }
})();
</script>
