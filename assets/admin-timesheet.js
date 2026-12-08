
(function($){
  function parseTime(t){
    if(!t) return null;
    var m = /^(\d{1,2}):(\d{2})$/.exec(t);
    if(!m) return null;
    var h = parseInt(m[1],10), mm = parseInt(m[2],10);
    if(isNaN(h)||isNaN(mm)) return null;
    return h + (mm/60);
  }
  function spanHours(i,o){
    var a = parseTime(i), b = parseTime(o);
    if(a==null || b==null) return 0;
    var d = b - a;
    return d > 0 ? Math.round(d*100)/100 : 0;
  }
  function num(v){ v=parseFloat(v); return isNaN(v)?0: v; }

  // No overnight shifts: flag an Out that isn't after its In. setCustomValidity also
  // stops the Update button from submitting until it's fixed.
  function markPair($in, $out){
    var a = parseTime($in.val()), b = parseTime($out.val());
    var bad = (a != null && b != null && b <= a);
    var el = $out.get(0);
    if(el && el.setCustomValidity) el.setCustomValidity(bad ? 'Time Out must be later than Time In (no overnight shifts).' : '');
    $out.css('outline', bad ? '2px solid #d63638' : '');
  }

  function recalc(){
    var reg=0,vac=0,sick=0,pers=0,hol=0,unp=0,ot=0,grand=0;
    var wkWorked=[0,0], wkPaid=[0,0];
    $('#tt-admin-grid tbody tr.tt-row').each(function(i){
      var $tr = $(this);
      var $ins = $tr.find('.tt-in'), $outs = $tr.find('.tt-out');
      var h = 0, spans = [];
      $ins.each(function(k){
        var $in = $(this), $out = $outs.eq(k);
        markPair($in, $out);
        h += spanHours($in.val(), $out.val());
        if(this.setCustomValidity) this.setCustomValidity('');
        $in.css('outline', '');
        var a = parseTime($in.val()), b = parseTime($out.val());
        if(a != null && b != null && b > a) spans.push({a: a, b: b, $in: $in});
      });
      // A day's shifts may touch (Out 1 = In 2) but not overlap (the server refuses the save
      // otherwise). Flag the In of the later-numbered shift in each overlapping pair.
      for(var x = 0; x < spans.length; x++){
        for(var y = x + 1; y < spans.length; y++){
          if(spans[x].a < spans[y].b && spans[y].a < spans[x].b){
            var el = spans[y].$in.get(0);
            if(el && el.setCustomValidity) el.setCustomValidity('Shift ' + spans[y].$in.data('shift') + ' overlaps shift ' + spans[x].$in.data('shift') + '.');
            spans[y].$in.css('outline', '2px solid #d63638');
          }
        }
      }
      var v = num($tr.find('.tt-vac').val());
      var s = num($tr.find('.tt-sick').val());
      var p = num($tr.find('.tt-pers').val());
      var hh= num($tr.find('.tt-hol').val());
      var u = num($tr.find('.tt-unp').val());
      var o = num($tr.find('.tt-ot').val());
      var dayTotal = Math.round((h+v+s+p+hh+u+o)*100)/100;
      $tr.find('.tt-daily-total').text(dayTotal.toFixed(2));

      reg += h; vac += v; sick += s; pers += p; hol += hh; unp += u; ot += o; grand += dayTotal;
      var w = i < 7 ? 0 : 1;
      wkWorked[w] += h; wkPaid[w] += v+s+p+hh+o;
    });
    // Comp time earned: hours over 40 a week, paid leave (not unpaid) counted; it comes out
    // of Regular and the Grand Total. Same rule as tt_calculate_totals().
    var comp = 0;
    for(var w2 = 0; w2 < 2; w2++){
      comp += Math.min(wkWorked[w2], Math.max(0, wkWorked[w2] + wkPaid[w2] - 40));
    }
    comp = Math.round(comp*100)/100;
    reg -= comp; grand -= comp;
    $('.tt-total-comp').text(comp.toFixed(2));
    $('.tt-total-reg').text(reg.toFixed(2));
    $('.tt-total-vac').text(vac.toFixed(2));
    $('.tt-total-sick').text(sick.toFixed(2));
    $('.tt-total-pers').text(pers.toFixed(2));
    $('.tt-total-hol').text(hol.toFixed(2));
    $('.tt-total-unp').text(unp.toFixed(2));
    $('.tt-total-ot').text(ot.toFixed(2));
    $('.tt-total-grand').text(grand.toFixed(2));
  }

  $(document).on('input change', '#tt-admin-metabox input', recalc);
  $(document).ready(recalc);
})(jQuery);
