// pdf-print.js — wires the theme's PDF button (#pdf-button-v2 or #pdf-button) on a single
// timesheet page to the plugin's server-built PDF (Dompdf, two pages: summary + time
// worksheet). The URL, with its nonce, comes from PHP as MyPluginPDF.url.
document.addEventListener('DOMContentLoaded', function () {
  var btn = document.getElementById('pdf-button-v2') || document.getElementById('pdf-button');
  var url = window.MyPluginPDF && window.MyPluginPDF.url;
  if (!btn || !url) return;

  btn.addEventListener('click', function (e) {
    e.preventDefault();
    // The response is a download (Content-Disposition: attachment), so the page stays put.
    window.location.href = url;
  });
});
