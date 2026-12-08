(function($){
  $(function(){
    const MS_DAY = 24*60*60*1000;
    const anchor = new Date(2026, 0, 11); // Sun, 01/11/2026 (month is 0-based)
    anchor.setHours(0,0,0,0);

    function addDays(dateObj, days){
      const d = new Date(dateObj.getTime());
      d.setDate(d.getDate() + days);
      d.setHours(0,0,0,0);
      return d;
    }
    function daysBetween(a,b){
      const A = Date.UTC(a.getFullYear(), a.getMonth(), a.getDate());
      const B = Date.UTC(b.getFullYear(), b.getMonth(), b.getDate());
      return Math.floor((A - B) / 86400000);
    }
    const today = new Date(); today.setHours(0,0,0,0);

    const sel = $('#pay-period');
    const timeBody = $('#time-grid .time-body');
    const ptoBody = $('#pto-grid .pto-body');

    // Lists the 2 previous periods (people often fill in a sheet just after its period ends),
    // the current one (selected by default) and the next 7.
    const PAST_PERIODS = 2;
    function buildDropdown(){
      sel.empty();
      let diff = daysBetween(today, anchor);
      let cur = Math.floor(diff/14);
      if(cur<0)cur=0;
      for(let i=Math.max(0, cur-PAST_PERIODS);i<cur+8;i++){
        let st = addDays(anchor, i*14);
      if(st.getDay() !== 0){
        const delta = (7 - st.getDay()) % 7; // Saturday->+1
        console.warn('[Time Tracker] Pay period start not Sunday; auto-normalizing.', st);
        st = addDays(st, delta);
      }
        let en = addDays(st, 13);
        let val = `${st.getFullYear()}-${String(st.getMonth()+1).padStart(2,'0')}-${String(st.getDate()).padStart(2,'0')}`;
        let txt = `${st.getMonth()+1}/${st.getDate()}/${st.getFullYear()} – ${en.getMonth()+1}/${en.getDate()}/${en.getFullYear()}`;
        sel.append($('<option>').val(val).text(txt).prop('selected', i === cur));
      }
    }

    function parseYMD(s){
      let [y,m,d]=s.split('-').map(Number);
      return new Date(y,m-1,d);
    }

    // Hours for one In/Out pair. There are no overnight shifts, so an Out at or before its
    // In is flagged (setCustomValidity blocks Save Draft / Submit) and counts as 0.
    function ttShiftHours($in, $out){
      const a = $in.val(), b = $out.val();
      let hrs = 0, bad = false;
      if(a && b){
        hrs = (new Date(`1970-01-01T${b}`) - new Date(`1970-01-01T${a}`)) / 3600000;
        if(!(hrs > 0)){ bad = true; hrs = 0; }
      }
      const el = $out.get(0);
      if(el && el.setCustomValidity) el.setCustomValidity(bad ? 'Time Out must be later than Time In (no overnight shifts).' : '');
      $in.css('outline', ''); // also clears any "missing time" flag from the Submit check
      $out.css('outline', bad ? '2px solid #d63638' : '');
      return hrs;
    }

    // Time In/Out pairs per day (set in PHP: TT_SHIFTS / TT_SHIFTS_DEFAULT).
    const TT = window.TT_AJAX || {};
    const SHIFTS = parseInt(TT.shifts, 10) || 4;
    const SHIFTS_DEFAULT = parseInt(TT.shifts_default, 10) || 2;
    const SHOW_ALL_SHIFTS = !!TT.show_all_shifts;
    const WEEK_HOURS = parseFloat(TT.week_hours) || 40; // over this in a week = Comp Time

    // Vacation, sick and personal leave are typed in tenths of an hour, 0.1 up to LEAVE_MAX
    // (8). The server rounds and caps the same way (tt_clean_leave).
    const LEAVE_MAX = parseFloat(TT.leave_max) || 8;
    // "" for zero/blank, else the hours to one decimal without trailing zeros ("0.3", "8").
    function ttLeaveText(v){
      const h = Math.min(LEAVE_MAX, Math.max(0, Math.round((parseFloat(v) || 0) * 10) / 10));
      return h ? String(h) : '';
    }
    function ttLeaveInput(name, cls, label){
      return `<input type="number" name="${name}" class="${cls} tt-leave" min="0" max="${LEAVE_MAX}" step="0.1"`
           + ` inputmode="decimal" placeholder="0" aria-label="${label}">`;
    }

    // The In/Out inputs of one row's shift n (1-based).
    function ttShift($row, n){
      return { $in: $row.find(`.tt-in[data-shift="${n}"]`), $out: $row.find(`.tt-out[data-shift="${n}"]`) };
    }

    // Employees start with SHIFTS_DEFAULT pairs; the rest are hidden columns until they
    // press "+ Add shifts" or a loaded sheet has times in them. Managers/admins see all.
    function ttShowExtraShifts(show){
      if(SHOW_ALL_SHIFTS) return;
      $('#time-grid').toggleClass('tt-shifts-collapsed', !show);
      $('.tt-add-shifts-row').toggle(!show);
    }
    function ttExtraShiftsUsed(){
      return $('#time-grid .time-body .tt-shift-extra input').filter(function(){ return !!this.value; }).length > 0;
    }
    $(document).on('click', '#tt-add-shifts', function(){
      ttShowExtraShifts(true);
      const first = $('#time-grid .time-body .tt-shift-extra input').get(0);
      if(first) first.focus();
    });

    // On Submit (not Save Draft), every started shift needs both a Time In and a Time Out.
    $(document).on('click', '#tt-submit-btn', function(e){
      let firstBad = null;
      $('#time-grid .time-body tr').each(function(){
        for(let n = 1; n <= SHIFTS; n++){
          const { $in: $i, $out: $o } = ttShift($(this), n);
          if(!!$i.val() !== !!$o.val()){
            const $empty = $i.val() ? $o : $i;
            $empty.css('outline', '2px solid #d63638');
            if(!firstBad) firstBad = $empty;
          }
        }
      });
      if(firstBad){
        e.preventDefault();
        ttSetStatus('Each shift needs both a Time In and a Time Out before you submit (highlighted in red).');
        firstBad.get(0).focus();
      }
    });

    function recalcAll(){
      let sums={hrs:0,vac:0,sick:0,pers:0,hol:0,unp:0,ot:0,all:0};
      const wkWorked=[0,0], wkPaid=[0,0];
      $('#time-grid .time-body tr').each(function(i){
        let total=0;
        const spans=[];
        for(let n = 1; n <= SHIFTS; n++){
          const s = ttShift($(this), n);
          total += ttShiftHours(s.$in, s.$out); // also clears this In's outline
          const el = s.$in.get(0);
          if(el && el.setCustomValidity) el.setCustomValidity('');
          const a = s.$in.val(), b = s.$out.val();
          if(a && b && b > a) spans.push({ n, a, b, $in: s.$in });
        }
        // A day's shifts may touch (Out 1 = In 2) but not overlap. Times are HH:MM, so
        // string comparison orders them correctly. Flag the later-numbered shift's In.
        for(let x = 0; x < spans.length; x++){
          for(let y = x + 1; y < spans.length; y++){
            if(spans[x].a < spans[y].b && spans[y].a < spans[x].b){
              const el = spans[y].$in.get(0);
              if(el && el.setCustomValidity) el.setCustomValidity(`Shift ${spans[y].n} overlaps shift ${spans[x].n}.`);
              spans[y].$in.css('outline', '2px solid #d63638');
            }
          }
        }
        $(this).find('.hours-total').text(total.toFixed(2));
        let ptoRow = $('#pto-grid .pto-body tr').eq(i);
        ptoRow.find('.pto-reg').text(total.toFixed(2));
        let vac=+ptoRow.find('.vac').val(), sick=+ptoRow.find('.sick').val();
        let pers=+ptoRow.find('.pers').val(), hol=+ptoRow.find('.hol').val();
        let unp=+ptoRow.find('.unp').val(), ot=+ptoRow.find('.ot').val();
        let rowTotal=total+vac+sick+pers+hol+unp+ot;
        ptoRow.find('.pto-total').text(rowTotal.toFixed(2));
        sums.hrs+=total; sums.vac+=vac; sums.sick+=sick; sums.pers+=pers;
        sums.hol+=hol; sums.unp+=unp; sums.ot+=ot; sums.all+=rowTotal;
        const w = i < 7 ? 0 : 1;
        wkWorked[w] += total; wkPaid[w] += vac+sick+pers+hol+ot;
      });
      // Comp Time: hours over 40 in each week (days 1–7, 8–14), paid leave counted, unpaid
      // not. It comes out of the worked hours, so Total Hours / Regular stop at 40 a week
      // less paid leave. Same rule as tt_calculate_totals() on the server.
      let comp = 0;
      for(let w = 0; w < 2; w++){
        const wkTotal = wkWorked[w] + wkPaid[w];
        comp += Math.min(wkWorked[w], Math.max(0, wkTotal - WEEK_HOURS));
        $('#tt-week' + (w + 1)).text(wkTotal.toFixed(2)).toggleClass('tt-week-over', wkTotal > WEEK_HOURS);
      }
      comp = Math.round(comp*100)/100;
      const regular = sums.hrs - comp;
      $('.tt-comp-earned').val(comp.toFixed(2));
      $('.tt-comp-box').toggleClass('tt-comp-active', comp > 0);
      $('#total-hours').text(regular.toFixed(2));
      $('#tot-reg').text(regular.toFixed(2)); $('#tot-vac').text(sums.vac.toFixed(2));
      $('#tot-sick').text(sums.sick.toFixed(2)); $('#tot-pers').text(sums.pers.toFixed(2));
      $('#tot-hol').text(sums.hol.toFixed(2)); $('#tot-unp').text(sums.unp.toFixed(2));
      $('#tot-ot').text(sums.ot.toFixed(2)); $('#tot-all').text((sums.all - comp).toFixed(2));
    }

    function buildGrids(startIso){
      let start=parseYMD(startIso);
      $('#print-period').text(sel.find('option:selected').text());
      timeBody.empty(); ptoBody.empty();
      for(let i=0;i<14;i++){
        let d = addDays(start, i);
        let lbl=d.toLocaleDateString('en-US',{weekday:'short',month:'numeric',day:'numeric',year:'numeric'});
        // Posted as shifts[day][n][in|out] (n 0-based), read by ttc_handle_submission.
        let shiftCells = '';
        for(let n = 1; n <= SHIFTS; n++){
          const extra = n > SHIFTS_DEFAULT ? ' class="tt-shift-extra"' : '';
          shiftCells += `<td${extra}><input type="time" name="shifts[${i}][${n-1}][in]" class="tt-in" data-shift="${n}" aria-label="Time In ${n}"></td>`
                      + `<td${extra}><input type="time" name="shifts[${i}][${n-1}][out]" class="tt-out" data-shift="${n}" aria-label="Time Out ${n}"></td>`;
        }
        let timeRow=$(`
          <tr>
            <td>${lbl}</td>
            ${shiftCells}
            <td class="hours-total">0.00</td>
          </tr>`);
        timeBody.append(timeRow);
        let ptoRow=$(`
          <tr>
            <td>${lbl}</td>
            <td class="pto-reg">0.00</td>
            <td>${ttLeaveInput(`vacation_${i}`, 'vac', `Vacation hours, ${lbl}`)}</td>
            <td>${ttLeaveInput(`sick_${i}`, 'sick', `Sick leave hours, ${lbl}`)}</td>
            <td>${ttLeaveInput(`personal_${i}`, 'pers', `Personal leave hours, ${lbl}`)}</td>
            <td><select name="holiday_${i}" class="hol"><option value="0.0">0</option><option value="8.0">8</option></select></td>
            <td><select name="unpaid_${i}" class="unp">` +
              Array.from({length:17},(_,n)=>`<option value="${(n*0.5).toFixed(1)}">${(n*0.5).toFixed(1)}</option>`).join('') +
            `</select></td>
            <td><select name="overtime_${i}" class="ot" aria-label="Comp time hours, ${lbl}">` + /* Comp Time; field keeps its old "overtime" name */
              Array.from({length:17},(_,n)=>`<option value="${(n*0.5).toFixed(1)}">${(n*0.5).toFixed(1)}</option>`).join('') +
            `</select></td>
            <td class="pto-total">0.00</td>
          </tr>`);
        ptoBody.append(ptoRow);
      }
      $('.tt-in, .tt-out, .vac, .sick, .pers, .hol, .unp, .ot').on('change', recalcAll);
      // Totals follow leave hours as they're typed; on leaving the field, snap the value to
      // what will be saved (nearest 0.1, capped at LEAVE_MAX), e.g. 2.25 → 2.3, 12 → 8.
      $('.tt-leave').on('input', recalcAll).on('change', function(){
        this.value = ttLeaveText(this.value);
        recalcAll();
      });
      ttShowExtraShifts(false); // a fresh/blank grid starts with the default shifts again
      recalcAll();
    }

    // Admin/manager employee dropdown: mirror the selected option's user ID into the
    // hidden override field. Done before the first load so it asks for the right employee.
    const empSelect = document.getElementById('employee-select');
    const empUidField = document.getElementById('tt-employee-uid-override');
    function ttSyncEmployeeUid(){
      if(!empSelect || !empUidField || empSelect.tagName !== 'SELECT') return;
      const opt = empSelect.options[empSelect.selectedIndex];
      empUidField.value = (opt && opt.dataset.uid) || '';
    }
    ttSyncEmployeeUid();

    buildDropdown();
    sel.on('change', () => buildGrids(sel.val()));
    buildGrids(sel.val());
    // Load existing draft/submission for the initially-selected period
    setTimeout(function(){
      if(typeof ttLoadMyTimesheet === 'function') ttLoadMyTimesheet(sel.val());
    }, 50);

  


    function ttGetParam(name){
      const params = new URLSearchParams(window.location.search);
      return params.get(name) || '';
    }

    function ttSetStatus(msg){
      const el = document.getElementById('tt-draft-status');
      if(el) el.textContent = msg || '';
      ttSetChangesNote('');
    }

    // Manager's "Request Changes" note, shown in its own box. Kept out of #tt-draft-status
    // because the certify block keys off that element's text.
    function ttSetChangesNote(note){
      let box = document.getElementById('tt-changes-note');
      if(!note){ if(box) box.remove(); return; }
      if(!box){
        box = document.createElement('div');
        box.id = 'tt-changes-note';
        box.style.cssText = 'margin:10px 0;padding:10px;border-left:4px solid #d63638;background:#fff;white-space:pre-wrap;';
        const table = document.querySelector('#tt-container .tt-table-wrapper');
        if(table) table.parentNode.insertBefore(box, table); else return;
      }
      box.textContent = 'Your manager requested changes: ' + note;
    }

    
    
    
    // Status badge under the form: a non-clickable colored label plus a line saying what
    // (if anything) the employee needs to do. Colors are in time-tracker.css.
    const TT_STATES = {
      none:          { label: 'Not started',   help: 'Nothing has been saved for this pay period yet.' },
      draft:         { label: 'Draft',         help: 'Saved as a draft, not yet sent to your manager. Submit it when it\'s complete.' },
      needs_changes: { label: 'Needs Changes', help: 'Your manager sent this back. Make the changes, then submit it again.' },
      submitted:     { label: 'Submitted',     help: 'Sent to your manager and waiting for approval. Nothing more to do. To change it, open the timesheet and choose Withdraw Submission.' },
      approved:      { label: 'Approved',      help: 'Approved. Nothing more to do: you don\'t need to submit this timesheet again.' },
    };
    function ttSetState(state, info){
      const box = document.getElementById('tt-state');
      if(!box) return;
      box.textContent = '';
      if(!state) return;
      const s = TT_STATES[state] || { label: state, help: '' };
      info = info || {};
      const badge = document.createElement('span');
      badge.className = 'tt-state-badge tt-state-badge--' + state;
      badge.textContent = s.label;
      const help = document.createElement('span');
      help.className = 'tt-state-help';
      let text = s.help;
      if(state === 'approved' && info.approved_by){
        text = 'Approved by ' + info.approved_by + '. Nothing more to do: you don\'t need to submit this timesheet again.';
      }
      help.textContent = text + ' ';
      if(info.view_url && (state === 'submitted' || state === 'approved')){
        const a = document.createElement('a');
        a.href = info.view_url;
        a.textContent = 'View timesheet';
        help.appendChild(a);
      }
      box.appendChild(badge);
      box.appendChild(help);
    }

    function ttPopulateFromData(payload){
      if(!payload) return;

      // Set hidden timesheet ID
      const idField = document.getElementById('tt-timesheet-id');
      if(idField && payload.timesheet_id) idField.value = payload.timesheet_id;

      const days = payload.days || [];

      for(let i=0;i<14;i++){
        const row = days[i] || {};
        const shifts = Array.isArray(row.shifts) ? row.shifts : [];

        // Holiday/unpaid/comp time selects use toFixed(1) option values ("0.0","0.5","1.0"…).
        // PHP floatval() returns bare floats (0, 0.5, 1…) which don't match those
        // strings, causing selects to silently reset to 0, so normalise them to one
        // decimal place. Vacation/sick/personal are typed fields: blank when zero.
        const vac  = ttLeaveText(row.vac  ?? row.vacation ?? 0);
        const sick = ttLeaveText(row.sick ?? 0);
        const pers = ttLeaveText(row.pers ?? row.personal ?? 0);
        const hol  = parseFloat(row.hol  ?? row.holiday  ?? 0).toFixed(1);
        const unp  = parseFloat(row.unp  ?? row.unpaid   ?? 0).toFixed(1);
        const ot   = parseFloat(row.ot   ?? row.overtime ?? 0).toFixed(1);

        // Fill JS-rendered grid (class-based)
        const tRow = $('#time-grid .time-body tr').eq(i);
        if(tRow && tRow.length){
          for(let n = 1; n <= SHIFTS; n++){
            const s = shifts[n-1] || {}, f = ttShift(tRow, n);
            f.$in.val(s.in || '');
            f.$out.val(s.out || '');
          }
        }
        const pRow = $('#pto-grid .pto-body tr').eq(i);
        if(pRow && pRow.length){
          pRow.find('.vac').val(vac);
          pRow.find('.sick').val(sick);
          pRow.find('.pers').val(pers);
          pRow.find('.hol').val(hol);
          pRow.find('.unp').val(unp);
          pRow.find('.ot').val(ot);
        }

        // Also fill any name-based fields if present (legacy or nested)
        const set = (name, val) => {
          const el = document.querySelector('[name="'+name+'"]');
          if(el) el.value = (val ?? '');
        };

        // Legacy names (if present)
        set(`vacation_${i}`, vac);
        set(`sick_${i}`, sick);
        set(`personal_${i}`, pers);
        set(`holiday_${i}`, hol);
        set(`unpaid_${i}`, unp);
        set(`overtime_${i}`, ot);

        // Nested names (if present)
        set(`tt_data[days][${i}][vac]`, vac);
        set(`tt_data[days][${i}][sick]`, sick);
        set(`tt_data[days][${i}][pers]`, pers);
        set(`tt_data[days][${i}][hol]`, hol);
        set(`tt_data[days][${i}][unp]`, unp);
        set(`tt_data[days][${i}][ot]`, ot);
      }

      // Open the extra shift columns if this sheet uses them, so no times are hidden.
      if(ttExtraShiftsUsed()) ttShowExtraShifts(true);

      // Recompute totals after programmatic population
      if(typeof recalcAll === 'function'){
        recalcAll();
      }
    }

    function ttSetLocked(locked){
      // Disable inputs if locked
      document.querySelectorAll('#tt-container input, #tt-container select, #tt-container textarea').forEach(el => {
        if(el.name === 'employee' || el.id === 'pay-period') return; // allow navigation
        if(el.id === 'tt-timesheet-id') return;
        if(el.type === 'hidden') return;
        el.disabled = !!locked;
      });
      // A submitted/approved sheet can't be saved, resubmitted or cleared from here (the
      // server refuses anyway), so turn off every action and hide the certification box.
      ['button[name="tt_action"][value="draft"]', '#tt-submit-btn', '#tt-clear-btn', '#tt-add-shifts'].forEach(sel => {
        const btn = document.querySelector(sel);
        if(btn) btn.disabled = !!locked;
      });
      const certBlock = document.getElementById('tt-certify-block');
      if(certBlock) certBlock.style.display = locked ? 'none' : '';
    }

    function ttLoadMyTimesheet(payPeriod){
      if(!window.TT_AJAX || !TT_AJAX.ajax_url) return;
      if(!payPeriod) return;
      const data = new FormData();
      data.append('action','tt_get_my_timesheet');
      data.append('pay_period', payPeriod);
      const qsTid = ttGetParam('timesheet_id');
      const hiddenTid = (document.getElementById('tt-timesheet-id')||{}).value || '';
      const tid = qsTid || hiddenTid;
      if(tid) data.append('timesheet_id', tid);
      if(empUidField && empUidField.value) data.append('employee_uid', empUidField.value);
      data.append('nonce', TT_AJAX.nonce || '');

      fetch(TT_AJAX.ajax_url, {method:'POST', credentials:'same-origin', body:data})
        .then(r=>r.json())
        .then(res=>{
          if(!res){ ttSetStatus('Could not load saved timesheet.'); return; }
          if(!res.success){
            ttSetStatus('Could not load saved timesheet (' + ((res && res.data && res.data.message) ? res.data.message : 'error') + ').');
            console.warn('[Time Tracker] AJAX load failed', res);
            return;
          }
          if(!res.data || !res.data.found){
            // new sheet
            const idField = document.getElementById('tt-timesheet-id');
            if(idField) idField.value='';
            ttSetLocked(false);
            ttSetStatus('');
            ttSetState('none');
            return;
          }
          const tsid = res.data.timesheet_id;
          const state = res.data.state || 'draft';
          const payload = res.data.data || {};
          payload.timesheet_id = tsid;
          ttPopulateFromData(payload);
          const locked = (state === 'submitted' || state === 'approved');
          ttSetLocked(locked);
          ttSetStatus('');
          ttSetState(state, res.data);
          ttSetChangesNote(res.data.changes_note || '');
        })
        .catch(()=>{});
    }

    // On pay period change, load existing draft/submission for this user
    const pp = document.getElementById('pay-period');
    if(pp){
      pp.addEventListener('change', function(){
        const val = this.value;
        ttSetState(''); // don't show the previous period's status while this one loads
        ttLoadMyTimesheet(val);
      });
    }

    // On employee change (admins/managers), blank the grid and load that employee's sheet.
    if(empSelect && empSelect.tagName === 'SELECT'){
      empSelect.addEventListener('change', function(){
        ttSyncEmployeeUid();
        buildGrids(sel.val());
        const idField = document.getElementById('tt-timesheet-id');
        if(idField) idField.value = '';
        ttSetLocked(false);
        ttSetStatus('');
        ttSetState('');
        ttLoadMyTimesheet(sel.val());
      });
    }

    // ── Clear Form ──────────────────────────────────────────────────────────
    // Rebuilds both grids with blank inputs for the currently selected period,
    // resets the hidden timesheet ID and status text, and unchecks the certify
    // checkbox. Nothing on the server changes until the user saves — but saving then
    // replaces this period's saved sheet (the server finds it by employee + period),
    // so the confirm message says so.
    function ttClearForm(){
      const currentPeriod = sel.val();
      if(!currentPeriod) return;

      // Rebuild grids blank (buildGrids empties both tbodies before filling)
      buildGrids(currentPeriod);

      // Clear the hidden timesheet ID so a Save Draft creates a new record
      // rather than overwriting the existing one
      const idField = document.getElementById('tt-timesheet-id');
      if(idField) idField.value = '';

      // Re-enable all inputs in case the sheet was locked
      ttSetLocked(false);

      // Clear status text
      ttSetStatus('');

      // Uncheck certification checkbox and hide any warning
      const certify = document.getElementById('tt-employee-certify');
      if(certify) certify.checked = false;
      const warning = document.getElementById('tt-certify-warning');
      if(warning) warning.style.display = 'none';

      // Show certify block in case it was hidden
      const certBlock = document.getElementById('tt-certify-block');
      if(certBlock) certBlock.style.display = '';
    }

    const clearBtn = document.getElementById('tt-clear-btn');
    if(clearBtn){
      clearBtn.addEventListener('click', function(){
        if(confirm('Clear all entered hours for this pay period?\n\nThis only clears the screen. If you then Save Draft or Submit, the blank form REPLACES the timesheet already saved for this period. To keep your saved sheet, reload the page instead of saving.')){
          ttClearForm();
        }
      });
    }
    // ────────────────────────────────────────────────────────────────────────

    // Support deep links: ?pay_period=YYYY-MM-DD&timesheet_id=123
    // Ensure pay_period is present in dropdown even if outside the 8-period window
    function ttEnsurePayPeriodOption(val){
      if(!val) return;
      const pp = document.getElementById('pay-period');
      if(!pp) return;
      for(const opt of pp.options){ if(opt.value === val) return; }
      try{
        const dt = parseYMD(val);
        const en = addDays(dt, 13);
        const txt = `${dt.getMonth()+1}/${dt.getDate()}/${dt.getFullYear()} – ${en.getMonth()+1}/${en.getDate()}/${en.getFullYear()}`;
        const opt = document.createElement('option');
        opt.value = val;
        opt.textContent = txt;
        pp.insertBefore(opt, pp.firstChild);
      }catch(e){
        const opt = document.createElement('option');
        opt.value = val;
        opt.textContent = val;
        pp.insertBefore(opt, pp.firstChild);
      }
    }

    const qp = ttGetParam('pay_period');
    if(qp && pp){
      ttEnsurePayPeriodOption(qp);
      pp.value = qp;
      pp.dispatchEvent(new Event('change'));
    }

});
})(jQuery);
