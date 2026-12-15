/* Stack Edit: "Edit Stack" in the Docker container menu, and the editor it opens.
 *
 * Unraid builds a container's menu on click with addDockerContainerContext(), which ends in
 * context.attach('#id', opts). We wrap it at runtime: for a container that belongs to a compose
 * project, the attach call gets one extra item. Nothing Unraid ships is modified, and if the
 * function is ever renamed this script simply does nothing.
 */
(function () {
  'use strict';
  var API = '/plugins/stack.edit/include/api.php';
  var stackOf = null; // container name -> compose project

  function post(data, timeoutMs) {
    data.csrf_token = window.csrf_token;
    return $.ajax({ url: API, type: 'POST', data: data, dataType: 'json', timeout: timeoutMs || 120000 }).then(
      function (r) { return r; },
      function (x, status) {
        if (status === 'timeout') return $.Deferred().reject({ error: 'the server did not answer in time', timeout: true });
        var r = x.responseJSON || {};
        return $.Deferred().reject(r.error ? r : { error: 'HTTP ' + x.status + ' ' + (x.responseText || '').slice(0, 200) });
      });
  }

  function install() {
    if (typeof window.addDockerContainerContext !== 'function' || !window.context || typeof window.context.attach !== 'function') return;
    if (window.addDockerContainerContext.__stackEdit) return;
    post({ action: 'map' }).then(function (r) { stackOf = r.map || {}; });

    var orig = window.addDockerContainerContext;
    var wrapped = function (container) {
      var project = stackOf && stackOf[container];
      if (!project) return orig.apply(this, arguments);
      var ctx = window.context, attach = ctx.attach;
      ctx.attach = function (sel, opts) {
        var item = { text: 'Edit Stack', icon: 'fa-pencil-square-o', action: function (e) { e.preventDefault(); open(project); } };
        var at = opts.length;
        for (var i = 0; i < opts.length; i++) if (opts[i] && opts[i].icon === 'fa-trash') { at = i; break; } // before Remove
        opts.splice(at, 0, item);
        return attach.call(this, sel, opts);
      };
      try { return orig.apply(this, arguments); } finally { ctx.attach = attach; }
    };
    wrapped.__stackEdit = true;
    window.addDockerContainerContext = wrapped;
  }

  // ---- editor ----
  var st = null; // { project, files, cur, buffers: {path: {text, rev, orig, info}}, editor }

  function esc(s) { return $('<div>').text(String(s)).html(); }
  function loadAce() {
    if (window.ace) return $.Deferred().resolve().promise();
    return $.ajax({ url: '/webGui/javascript/ace/ace.js', dataType: 'script', cache: true }).then(null, function () { return $.Deferred().resolve(); });
  }

  function open(project) {
    close();
    var $o = $(
      '<div id="se-overlay"><div id="se-box">' +
      '<div id="se-head"><span id="se-title"></span><span id="se-ctr"></span><button id="se-x" title="Close">&times;</button></div>' +
      '<div id="se-tabs"></div><div id="se-meta"></div>' +
      '<div id="se-edit"><div id="se-ace"></div><textarea id="se-text" spellcheck="false"></textarea></div>' +
      '<div id="se-msg"></div>' +
      '<div id="se-actions"><button id="se-save">Save</button> <button id="se-apply">Save &amp; Apply</button> ' +
      '<button id="se-build">Save &amp; Rebuild</button> ' +
      '<button id="se-reload" title="Discard edits to this file and load it from disk">Reload</button></div>' +
      '<pre id="se-log" hidden></pre></div></div>').appendTo('body');
    $('#se-title').text('Edit Stack: ' + project);
    $('#se-x').on('click', tryClose);
    $o.on('mousedown', function (e) { if (e.target.id === 'se-overlay') tryClose(); });
    $(document).on('keydown.stackedit', function (e) {
      if (e.key === 'Escape') tryClose();
      if ((e.ctrlKey || e.metaKey) && e.key === 's') { e.preventDefault(); save(false, false); }
    });
    $('#se-save').on('click', function () { save(false, false); });
    $('#se-apply').on('click', function () { save(true, false); });
    $('#se-build').on('click', function () { save(true, true); });
    $('#se-reload').on('click', reload);
    msg('Loading…');

    $.when(loadAce(), post({ action: 'files', project: project })).then(function (_a, r) {
      st = { project: project, files: r.files, builds: r.builds, buffers: {}, cur: null, editor: null };
      $('#se-ctr').text(r.containers.join(', '));
      $('#se-build').toggle(!!r.builds);
      if (window.ace) {
        $('#se-text').hide();
        st.editor = window.ace.edit('se-ace');
        st.editor.setOptions({ fontSize: '13px', tabSize: 2, useSoftTabs: true, showPrintMargin: false });
        if ($('body').css('background-color').match(/\d+/g).slice(0, 3).reduce(function (a, b) { return a + +b; }, 0) < 384) st.editor.setTheme('ace/theme/tomorrow_night');
      } else {
        $('#se-ace').hide();
      }
      var $t = $('#se-tabs');
      r.files.forEach(function (f, i) {
        var name = f.path.split('/').pop();
        $('<button class="se-tab">').attr('data-i', i).attr('title', f.path)
          .html(esc(name) + ' <small>' + esc(f.kind) + (f.exists ? '' : ', new') + '</small>')
          .on('click', function () { show(i); }).appendTo($t);
      });
      msg(r.configError ? 'docker compose config reports a problem (Dockerfiles and env files may be missing from the tabs until it is fixed):\n' + r.configError : '', !!r.configError);
      show(0);
    }, function (e) { msg(e.error || 'could not load the stack', true); });
  }

  function text() { return st.editor ? st.editor.getValue() : $('#se-text').val(); }

  function stash() {
    // A tab whose read is still pending, or failed, has no buffer: nothing to keep.
    var b = st && st.cur !== null && st.buffers[st.files[st.cur].path];
    if (b) b.text = text();
  }

  function show(i) {
    stash();
    st.cur = i;
    var f = st.files[i];
    $('.se-tab').removeClass('on').eq(i).addClass('on');
    var b = st.buffers[f.path];
    $('#se-save,#se-apply,#se-build').prop('disabled', true); // until this tab has loaded
    var done = function () {
      b = st.buffers[f.path];
      if (st.editor) {
        st.editor.session.setMode(f.kind === 'compose' ? 'ace/mode/yaml' : f.kind === 'dockerfile' ? 'ace/mode/dockerfile' : 'ace/mode/sh');
        st.editor.setValue(b.text, -1);
        st.editor.setReadOnly(!!b.info.readonly);
        st.editor.focus();
      } else {
        $('#se-text').val(b.text).prop('readonly', !!b.info.readonly);
      }
      meta(b.info);
      $('#se-save,#se-apply,#se-build').prop('disabled', !!b.info.readonly);
    };
    if (b) return done();
    var mine = st;
    post({ action: 'read', project: st.project, path: f.path }).then(function (r) {
      if (st !== mine) return; // editor closed or reopened meanwhile
      st.buffers[f.path] = { text: r.content, orig: r.content, rev: r.rev, info: r };
      if (st.cur === i) done(); // the user may have moved to another tab while this loaded
    }, function (e) {
      if (st !== mine || st.cur !== i) return;
      if (st.editor) { st.editor.setValue('', -1); st.editor.setReadOnly(true); } else $('#se-text').val('').prop('readonly', true);
      msg('Could not open ' + f.path + ': ' + (e.error || 'unknown error') + '. Press Reload to try again.', true);
    });
  }

  // Drop this file's buffer and read it again from disk.
  function reload() {
    if (!st || st.cur === null) return;
    var i = st.cur;
    delete st.buffers[st.files[i].path];
    st.cur = null; // so show() does not stash the discarded text
    st.warned = false;
    msg('');
    show(i);
  }

  function meta(f) {
    var bits = ['<code>' + esc(f.path) + '</code>'];
    if (!f.exists) bits.push('<span class="se-warn">does not exist yet; Save creates it</span>');
    if (f.git) bits.push('<span class="se-git">git ' + esc(f.git.branch) + ' in ' + esc(f.git.root) + (f.git.dirty ? ', <b>uncommitted changes</b>' : ', clean') + '</span>');
    if (f.readonly) bits.push('<span class="se-ro">read-only: ' + esc(f.readonly) + '</span>');
    else if (f.outside && !f.git) bits.push('<span class="se-warn">outside the stack folder</span>');
    if (f.real && f.real !== f.path) bits.push('<span class="se-warn">symlink to <code>' + esc(f.real) + '</code>, which is what gets saved</span>');
    $('#se-meta').html(bits.join(' · '));
  }

  function msg(t, bad) { $('#se-msg').text(t || '').toggleClass('bad', !!bad).toggle(!!t); }

  function save(apply, build) {
    if (!st) return;
    stash();
    var f = st.files[st.cur], b = st.buffers[f.path];
    if (!b) return msg('This file has not loaded; press Reload.', true);
    if (apply) {
      // Apply runs compose on what is on disk, so every other tab must be saved first.
      var others = unsaved().filter(function (p) { return p !== f.path; });
      if (others.length) return msg('Unsaved changes in ' + others.map(function (p) { return p.split('/').pop(); }).join(', ') + '. Save those tabs first, so Apply uses them.', true);
    }
    var changed = b.text !== b.orig || !f.exists;
    var then = function () { if (apply) runApply(build); };
    if (!changed) { if (!apply) msg('No changes to save.'); return then(); }
    msg('Saving…');
    var sent = b.text; // typing can go on while the save is in flight; only this text is saved
    post({ action: 'save', project: st.project, path: f.path, content: sent, rev: b.rev }).then(function (r) {
      b.rev = r.rev; b.orig = sent; f.exists = b.info.exists = true;
      b.info.git = r.git;
      if (st && st.files[st.cur] === f) meta(b.info);
      msg('Saved ' + f.path + (r.backup ? '. Previous version: ' + r.backup : '.'));
      then();
    }, function (e) { msg(e.error + (e.detail ? '\n' + e.detail : ''), true); });
  }

  function runApply(build) {
    var $log = $('#se-log').prop('hidden', false).text('Starting…');
    $('#se-actions button').prop('disabled', true);
    post({ action: 'apply', project: st.project, build: build ? '1' : '0' }).then(function () {
      var misses = 0;
      var tick = function () {
        if (!st) return;
        post({ action: 'log', project: st.project }, 10000).then(function (r) {
          misses = 0;
          $log.text(r.log);
          $log.scrollTop($log[0].scrollHeight);
          if (!r.done) return setTimeout(tick, 1000);
          $('#se-actions button').prop('disabled', false);
          msg(r.exit === 0 ? 'Applied: the stack is up to date.' : 'docker compose exited ' + r.exit + '; see the log.', r.exit !== 0);
          if (typeof window.loadlist === 'function') try { window.loadlist(); } catch (e) { /* Docker tab refresh is best effort */ }
        }, function (e) {
          if (++misses < 6) return setTimeout(tick, 2000); // a slow or lost poll is retried
          $('#se-actions button').prop('disabled', false);
          msg('Lost track of the apply: ' + (e.error || 'unknown error') + '. It may still be running; check the Docker tab.', true);
        });
      };
      tick();
    }, function (e) { $('#se-actions button').prop('disabled', false); msg(e.error, true); });
  }

  function unsaved() {
    if (!st) return [];
    stash();
    return Object.keys(st.buffers).filter(function (p) { return st.buffers[p].text !== st.buffers[p].orig; });
  }

  // Closing with unsaved edits asks once, in the editor itself: a second close discards them.
  function tryClose() {
    var u = unsaved();
    if (u.length && !(st && st.warned)) {
      st.warned = true;
      return msg('Unsaved changes in ' + u.map(function (p) { return p.split('/').pop(); }).join(', ') + '. Close again to discard them.', true);
    }
    close();
  }

  function close() {
    if (st && st.editor) st.editor.destroy();
    st = null;
    $(document).off('keydown.stackedit');
    $('#se-overlay').remove();
  }

  window.StackEdit = { open: open };
  $(install);
})();
