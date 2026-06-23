<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>AI Background Remover – Professional Lasso &amp; AI Tool</title>
  <meta name="description" content="Remove image backgrounds with AI precision. Draw a lasso around your subject and let AI handle the rest – preserves hair, fur, and fine details.">
  <link rel="stylesheet" href="assets/css/style.css">
  <!-- Material Symbols for icons -->
  <link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Material+Symbols+Rounded:opsz,wght,FILL,GRAD@20..48,100..700,0..1,-50..200&display=swap">
  <style>
    .ms { font-family: 'Material Symbols Rounded'; font-size: 20px; font-variation-settings: 'FILL' 0, 'wght' 400; vertical-align: middle; }
  </style>
</head>
<body>

  <!-- ═══════════════ HEADER / TOOLBAR ═══════════════ -->
  <header id="app-header" style="display: none;">
    <div class="logo">
      <svg width="28" height="28" viewBox="0 0 28 28" fill="none"><circle cx="14" cy="14" r="13" stroke="url(#lg)" stroke-width="2"/><path d="M9 14l3 3 7-7" stroke="url(#lg)" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"/><defs><linearGradient id="lg" x1="0" y1="0" x2="28" y2="28"><stop stop-color="#00d4ff"/><stop offset="1" stop-color="#7b2ff7"/></linearGradient></defs></svg>
      <span>BG Remover</span>
    </div>

    <!-- Tool Buttons -->
    <div class="toolbar-group">
      <button class="tool-btn active" id="btn-lasso" data-tool="lasso" title="Lasso Tool (L)">
        <span class="ms">gesture</span><span>Lasso</span>
      </button>
      <button class="tool-btn" id="btn-pan" data-tool="pan" title="Pan Tool (H)">
        <span class="ms">pan_tool</span><span>Pan</span>
      </button>
    </div>

    <!-- Zoom -->
    <div class="toolbar-group">
      <button class="tool-btn icon-only" id="btn-zoom-in" title="Zoom In (+)"><span class="ms">zoom_in</span></button>
      <button class="tool-btn icon-only" id="btn-zoom-out" title="Zoom Out (-)"><span class="ms">zoom_out</span></button>
      <button class="tool-btn" id="btn-fit" title="Fit to Screen (0)"><span class="ms">fit_screen</span><span>Fit</span></button>
      <button class="tool-btn icon-only" id="btn-reset" title="Reset View"><span class="ms">restart_alt</span></button>
    </div>

    <!-- Lasso Controls -->
    <div class="toolbar-group">
      <button class="tool-btn icon-only" id="btn-undo-lasso" title="Undo (Ctrl+Z)"><span class="ms">undo</span></button>
      <button class="tool-btn icon-only" id="btn-redo-lasso" title="Redo (Ctrl+Y)"><span class="ms">redo</span></button>
      <button class="tool-btn" id="btn-clear-lasso" title="Clear Selection (Del)"><span class="ms">delete</span><span>Clear</span></button>
    </div>

    <!-- Actions -->
    <div class="header-right">
      <button class="tool-btn" id="btn-add-images" title="Add More Images"><span class="ms">add_photo_alternate</span><span>Add</span></button>
      <button class="tool-btn" id="btn-shortcuts" title="Keyboard Shortcuts (?)"><span class="ms">keyboard</span></button>
      <button class="tool-btn" id="btn-sidebar-toggle" title="Toggle Sidebar"><span class="ms">side_navigation</span></button>
      <button class="btn-primary" id="btn-remove-bg" title="Remove Background (Enter)">
        <span class="ms">auto_fix_high</span> Remove BG
      </button>
    </div>
  </header>

  <!-- ═══════════════ MAIN LAYOUT ═══════════════ -->
  <main id="app-main" style="display: none;">

    <!-- Canvas Area -->
    <div id="canvas-area">
      <canvas id="main-canvas"></canvas>
      <div id="zoom-badge">100%</div>
      <div id="canvas-info"></div>
    </div>

    <!-- Right Sidebar -->
    <aside id="sidebar">
      <!-- Images -->
      <div class="sidebar-section">
        <div class="section-title">Images</div>
        <div class="thumb-list" id="thumb-list">
          <div class="add-thumb" id="add-thumb-btn" title="Add Image">+</div>
        </div>
      </div>

      <!-- Image Type Settings -->
      <div class="sidebar-section">
        <div class="section-title">Image Type &amp; Pipeline</div>
        <div style="display:flex;flex-direction:column;gap:8px;">
          <div style="display:flex;justify-content:space-between;align-items:center;">
            <label for="select-image-type" style="font-size:0.75rem;color:var(--text-secondary);font-weight:500;">Pipeline Mode</label>
          </div>
          <div style="position:relative;">
            <select id="select-image-type" style="width:100%;background:var(--bg-glass);border:1px solid var(--border-glass);color:var(--text-primary);padding:8px 30px 8px 10px;border-radius:var(--radius-sm);outline:none;font-size:0.8rem;cursor:pointer;font-family:inherit;appearance:none;-webkit-appearance:none;background-image:url(&quot;data:image/svg+xml;utf8,<svg fill='%23e8eaf6' height='24' viewBox='0 0 24 24' width='24' xmlns='http://www.w3.org/2000/svg'><path d='M7 10l5 5 5-5z'/></svg>&quot;);background-repeat:no-repeat;background-position:right 8px center;background-size:16px;">
              <option value="auto" style="background:var(--bg-secondary);">Auto Detect</option>
              <option value="photo" style="background:var(--bg-secondary);">Photo (AI rembg)</option>
              <option value="logo" style="background:var(--bg-secondary);">Logo / Graphic (OpenCV)</option>
            </select>
          </div>
          <div id="detection-info" style="font-size:0.72rem;color:var(--text-secondary);margin-top:4px;display:none;line-height:1.4;background:rgba(255,255,255,0.02);padding:8px 10px;border-radius:var(--radius-sm);border:1px solid var(--border-glass);">
            Auto Detected: <span id="detected-type" style="font-weight:600;color:var(--accent);">None</span> 
            (<span id="detected-confidence">0%</span>)
          </div>
          <div id="detection-warning" style="font-size:0.72rem;color:var(--warning);margin-top:2px;display:none;line-height:1.4;background:rgba(255,171,0,0.08);padding:8px 10px;border-radius:var(--radius-sm);border:1px solid rgba(255,171,0,0.15);align-items:center;gap:6px;">
            <span class="ms" style="font-size:14px;color:var(--warning);">warning</span> Detection confidence is low. Please verify.
          </div>
        </div>
      </div>

      <!-- Lasso Info -->
      <div class="sidebar-section">
        <div class="section-title">Lasso Selection</div>
        <p style="font-size:.78rem;color:var(--text-secondary);line-height:1.5;margin-bottom:12px;">
          Draw around the object you want to keep. The AI will refine the edges and remove the background.
        </p>
        <div class="lasso-controls">
          <button class="tool-btn" id="btn-undo-lasso-sb" onclick="undoLasso()" title="Undo"><span class="ms">undo</span> Undo</button>
          <button class="tool-btn" id="btn-redo-lasso-sb" onclick="redoLasso()" title="Redo"><span class="ms">redo</span> Redo</button>
          <button class="tool-btn" onclick="clearLasso()" title="Clear"><span class="ms">delete</span> Clear</button>
        </div>
      </div>

      <!-- Quick Actions -->
      <div class="sidebar-section">
        <div class="section-title">Actions</div>
        <div style="display:flex;flex-direction:column;gap:8px;">
          <button class="btn-primary" onclick="removeBackground()" style="width:100%;justify-content:center;">
            <span class="ms">auto_fix_high</span> Remove Background
          </button>
          <button class="btn-secondary" id="btn-batch" style="width:100%;justify-content:center;">
            <span class="ms">batch_prediction</span> Batch Process All
          </button>
        </div>
      </div>

      <!-- Tips -->
      <div class="sidebar-section">
        <div class="section-title">Tips</div>
        <ul style="font-size:.75rem;color:var(--text-secondary);line-height:1.7;padding-left:16px;">
          <li>Hold <kbd style="background:var(--bg-glass);padding:1px 5px;border-radius:3px;font-size:.7rem;">Space</kbd> to pan</li>
          <li>Scroll to zoom in/out</li>
          <li>Draw near start point to close lasso</li>
          <li>Press <kbd style="background:var(--bg-glass);padding:1px 5px;border-radius:3px;font-size:.7rem;">Enter</kbd> to process</li>
          <li>Press <kbd style="background:var(--bg-glass);padding:1px 5px;border-radius:3px;font-size:.7rem;">Esc</kbd> to clear</li>
        </ul>
      </div>
    </aside>
  </main>

  <!-- ═══════════════ UPLOAD OVERLAY ═══════════════ -->
  <div id="upload-overlay">
    <div class="drop-zone">
      <div class="drop-zone-icon">
        <svg width="32" height="32" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M21 15v4a2 2 0 01-2 2H5a2 2 0 01-2-2v-4"/><polyline points="17 8 12 3 7 8"/><line x1="12" y1="3" x2="12" y2="15"/></svg>
      </div>
      <h2>Upload Your Image</h2>
      <p>Drag &amp; drop your images here, or click to browse</p>
      <button class="browse-btn" type="button">
        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="3" y="3" width="18" height="18" rx="2"/><circle cx="8.5" cy="8.5" r="1.5"/><path d="M21 15l-5-5L5 21"/></svg>
        Browse Files
      </button>
      <div class="formats">Supports: JPG, JPEG, PNG, WEBP &bull; Max 20 MB each &bull; Up to 10 images</div>
    </div>
    <input type="file" id="file-input" accept=".jpg,.jpeg,.png,.webp" multiple class="sr-only">
  </div>

  <!-- ═══════════════ PROCESSING OVERLAY ═══════════════ -->
  <div id="processing-overlay" class="hidden">
    <div class="spinner"></div>
    <div class="processing-text">Processing your image...</div>
    <div class="processing-sub">AI is detecting edges and removing background</div>
    <div class="progress-bar-wrap">
      <div class="progress-bar-fill"></div>
    </div>
  </div>

  <!-- ═══════════════ COMPARE OVERLAY ═══════════════ -->
  <div id="compare-overlay" class="hidden">
    <div class="compare-header">
      <h3>Before &amp; After</h3>
      <button class="btn-secondary" id="btn-back-editor"><span class="ms">arrow_back</span> Back to Editor</button>
    </div>
    <div class="compare-container">
      <img class="compare-result" src="" alt="Result">
      <img class="compare-original" src="" alt="Original">
      <div class="compare-slider"></div>
      <div class="compare-labels">
        <span>Original</span>
        <span>Result</span>
      </div>
    </div>
    <div class="compare-actions">
      <button class="btn-success" id="download-btn"><span class="ms">download</span> Download PNG</button>
      <button class="btn-secondary" id="btn-close-compare"><span class="ms">close</span> Close</button>
    </div>
  </div>

  <!-- ═══════════════ KEYBOARD SHORTCUTS MODAL ═══════════════ -->
  <div id="shortcuts-modal" class="hidden">
    <div class="shortcuts-card">
      <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:16px;">
        <h3 style="margin:0;">Keyboard Shortcuts</h3>
        <button class="tool-btn icon-only" id="btn-close-shortcuts"><span class="ms">close</span></button>
      </div>
      <div class="shortcut-row"><span>Lasso Tool</span><span class="shortcut-key"><kbd>L</kbd></span></div>
      <div class="shortcut-row"><span>Pan / Hand Tool</span><span class="shortcut-key"><kbd>H</kbd></span></div>
      <div class="shortcut-row"><span>Hold to Pan</span><span class="shortcut-key"><kbd>Space</kbd></span></div>
      <div class="shortcut-row"><span>Zoom In</span><span class="shortcut-key"><kbd>+</kbd></span></div>
      <div class="shortcut-row"><span>Zoom Out</span><span class="shortcut-key"><kbd>-</kbd></span></div>
      <div class="shortcut-row"><span>Fit to Screen</span><span class="shortcut-key"><kbd>0</kbd></span></div>
      <div class="shortcut-row"><span>Undo</span><span class="shortcut-key"><kbd>Ctrl</kbd><kbd>Z</kbd></span></div>
      <div class="shortcut-row"><span>Redo</span><span class="shortcut-key"><kbd>Ctrl</kbd><kbd>Y</kbd></span></div>
      <div class="shortcut-row"><span>Clear Selection</span><span class="shortcut-key"><kbd>Delete</kbd></span></div>
      <div class="shortcut-row"><span>Remove Background</span><span class="shortcut-key"><kbd>Enter</kbd></span></div>
      <div class="shortcut-row"><span>Close / Cancel</span><span class="shortcut-key"><kbd>Esc</kbd></span></div>
    </div>
  </div>

  <!-- ═══════════════ TOASTS ═══════════════ -->
  <div id="toast-container"></div>

  <!-- ═══════════════ SCRIPTS ═══════════════ -->
  <script src="assets/js/canvas-editor.js"></script>
  <script src="assets/js/app.js"></script>
</body>
</html>