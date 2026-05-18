/**
 * Stemple – Admin JS
 * Media Library picker + dynamic stem rows.
 */
(function(){
  'use strict';

  const MAX_STEMS = 6;

  /* ---------------------------------------------------------- */
  /*  WP Media Library picker                                   */
  /* ---------------------------------------------------------- */

  document.addEventListener('click', function(e){
    const btn = e.target.closest('.st-browse-media');
    if (!btn) return;
    e.preventDefault();

    const targetId  = btn.dataset.target;
    const mediaType = btn.dataset.mediaType || '';
    const input     = document.getElementById(targetId);
    if (!input) return;

    const frame = wp.media({
      title:    btn.dataset.title || 'Select File',
      multiple: false,
      library:  mediaType ? { type: mediaType } : {},
    });

    frame.on('select', function(){
      const url = frame.state().get('selection').first().toJSON().url;
      input.value = url;
      input.dispatchEvent(new Event('change'));
    });

    frame.open();
  });

  /* ---------------------------------------------------------- */
  /*  Dynamic stem rows                                         */
  /* ---------------------------------------------------------- */

  const container = document.getElementById('st-stems');
  const addBtn    = document.getElementById('st-add-stem');

  if (container && addBtn) {
    addBtn.addEventListener('click', function(){
      const rows = container.querySelectorAll('.st-stem-row');
      if (rows.length >= MAX_STEMS) return;
      const idx = rows.length;
      const row = document.createElement('div');
      row.className = 'st-stem-row';
      row.innerHTML =
        '<label>Stem ' + (idx + 1) + '</label>' +
        '<input type="url" name="stems[' + idx + '][url]" id="st-stem-url-' + idx + '" class="regular-text" placeholder="Audio URL">' +
        '<button type="button" class="button st-browse-media" data-target="st-stem-url-' + idx + '" data-media-type="audio" data-title="Select Audio Stem">Browse</button>' +
        '<input type="text" name="stems[' + idx + '][label]" class="small-text" placeholder="Label">' +
        '<button type="button" class="button st-remove-stem">&times;</button>';
      container.appendChild(row);
      updateStemUI();
    });

    container.addEventListener('click', function(e){
      if (!e.target.classList.contains('st-remove-stem')) return;
      e.target.closest('.st-stem-row').remove();
      reindex();
      updateStemUI();
    });
  }

  function reindex(){
    if (!container) return;
    container.querySelectorAll('.st-stem-row').forEach(function(row, i){
      row.querySelector('label').textContent = 'Stem ' + (i + 1);
      const urlInput = row.querySelector('input[type="url"]');
      urlInput.name = 'stems[' + i + '][url]';
      urlInput.id   = 'st-stem-url-' + i;
      row.querySelector('input[type="text"]').name = 'stems[' + i + '][label]';
      row.querySelector('.st-browse-media').dataset.target = 'st-stem-url-' + i;
    });
  }

  function updateStemUI(){
    if (!addBtn || !container) return;
    const count = container.querySelectorAll('.st-stem-row').length;
    addBtn.disabled = count >= MAX_STEMS;
  }

  // Init on load
  updateStemUI();

  /* ---------------------------------------------------------- */
  /*  WP Color Picker init                                      */
  /* ---------------------------------------------------------- */

  if (window.jQuery && jQuery.fn.wpColorPicker) {
    jQuery('.st-color-picker').wpColorPicker();
  }

  /* ---------------------------------------------------------- */
  /*  Copy shortcode to clipboard                               */
  /* ---------------------------------------------------------- */

  document.addEventListener('click', function(e){
    const btn = e.target.closest('.st-copy-shortcode');
    if (!btn) return;
    e.preventDefault();
    const input = document.getElementById(btn.dataset.target);
    if (!input) return;
    navigator.clipboard.writeText(input.value).then(function(){
      const orig = btn.textContent;
      btn.textContent = 'Copied!';
      setTimeout(function(){ btn.textContent = orig; }, 1500);
    });
  });
})();
