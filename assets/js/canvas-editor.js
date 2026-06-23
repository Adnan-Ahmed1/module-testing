/**
 * canvas-editor.js – Canvas Editor, Lasso Tool & Zoom/Pan
 * Background Remover Application
 */

/* ========== STATE ========== */
const State = {
  images: [],           // {file, filename, url, width, height, img, outputUrl}
  activeIndex: -1,
  canvas: null,
  ctx: null,
  // Transform
  scale: 1,
  offsetX: 0,
  offsetY: 0,
  isPanning: false,
  panStartX: 0,
  panStartY: 0,
  // Lasso
  lassoPoints: [],
  isDrawing: false,
  lassoClosed: false,
  // Tool: 'lasso' | 'pan'
  tool: 'lasso',
  // Undo/Redo
  undoStack: [],
  redoStack: [],
  // Processing
  processing: false,
};

/* ========== INIT ========== */
function initCanvas() {
  State.canvas = document.getElementById('main-canvas');
  State.ctx = State.canvas.getContext('2d');
  resizeCanvas();
  window.addEventListener('resize', resizeCanvas);
  bindCanvasEvents();
  bindToolbarEvents();
  bindKeyboardShortcuts();
  loadSession();
}

function resizeCanvas() {
  const area = document.getElementById('canvas-area');
  State.canvas.width = area.clientWidth;
  State.canvas.height = area.clientHeight;
  render();
}

/* ========== RENDERING ========== */
function render() {
  const { ctx, canvas, scale, offsetX, offsetY } = State;
  ctx.clearRect(0, 0, canvas.width, canvas.height);

  const img = getActiveImage();
  if (!img) return;

  ctx.save();
  ctx.translate(offsetX, offsetY);
  ctx.scale(scale, scale);
  ctx.drawImage(img, 0, 0);
  ctx.restore();

  // Draw lasso
  drawLasso();
  updateZoomBadge();
  updateCanvasInfo();
}

function getActiveImage() {
  if (State.activeIndex < 0 || State.activeIndex >= State.images.length) return null;
  return State.images[State.activeIndex].img;
}

function drawLasso() {
  const { ctx, lassoPoints, lassoClosed, scale, offsetX, offsetY } = State;
  if (lassoPoints.length < 1) return;

  ctx.save();
  ctx.translate(offsetX, offsetY);
  ctx.scale(scale, scale);

  // Draw filled selection area with transparency
  if (lassoPoints.length > 2) {
    ctx.beginPath();
    ctx.moveTo(lassoPoints[0].x, lassoPoints[0].y);
    for (let i = 1; i < lassoPoints.length; i++) {
      ctx.lineTo(lassoPoints[i].x, lassoPoints[i].y);
    }
    if (lassoClosed) ctx.closePath();
    ctx.fillStyle = 'rgba(0, 212, 255, 0.12)';
    ctx.fill();
  }

  // Draw path outline
  ctx.beginPath();
  ctx.moveTo(lassoPoints[0].x, lassoPoints[0].y);
  for (let i = 1; i < lassoPoints.length; i++) {
    ctx.lineTo(lassoPoints[i].x, lassoPoints[i].y);
  }
  if (lassoClosed) ctx.closePath();

  ctx.strokeStyle = '#00d4ff';
  ctx.lineWidth = 2 / scale;
  ctx.setLineDash([6 / scale, 4 / scale]);
  ctx.lineDashOffset = -(Date.now() / 50) % 20;
  ctx.stroke();
  ctx.setLineDash([]);

  // Draw points
  lassoPoints.forEach((pt, i) => {
    ctx.beginPath();
    const r = i === 0 ? 5 / scale : 3 / scale;
    ctx.arc(pt.x, pt.y, r, 0, Math.PI * 2);
    ctx.fillStyle = i === 0 ? '#00e676' : '#00d4ff';
    ctx.fill();
    ctx.strokeStyle = '#fff';
    ctx.lineWidth = 1.5 / scale;
    ctx.stroke();
  });

  ctx.restore();

  // Marching ants animation
  if (!lassoClosed && lassoPoints.length > 0) {
    requestAnimationFrame(render);
  }
}

/* ========== ZOOM & PAN ========== */
function zoomAt(delta, cx, cy) {
  const oldScale = State.scale;
  State.scale = Math.min(10, Math.max(0.05, State.scale * (1 + delta)));
  const ratio = State.scale / oldScale;
  State.offsetX = cx - (cx - State.offsetX) * ratio;
  State.offsetY = cy - (cy - State.offsetY) * ratio;
  render();
}

function fitToScreen() {
  const img = getActiveImage();
  if (!img) return;
  const area = document.getElementById('canvas-area');
  const pad = 40;
  const sx = (area.clientWidth - pad) / img.naturalWidth;
  const sy = (area.clientHeight - pad) / img.naturalHeight;
  State.scale = Math.min(sx, sy, 1);
  State.offsetX = (area.clientWidth - img.naturalWidth * State.scale) / 2;
  State.offsetY = (area.clientHeight - img.naturalHeight * State.scale) / 2;
  render();
}

function resetView() {
  State.scale = 1;
  State.offsetX = 0;
  State.offsetY = 0;
  fitToScreen();
}

function updateZoomBadge() {
  const el = document.getElementById('zoom-badge');
  if (el) el.textContent = Math.round(State.scale * 100) + '%';
}

function updateCanvasInfo() {
  const el = document.getElementById('canvas-info');
  const img = getActiveImage();
  if (el && img) {
    el.textContent = `${img.naturalWidth} × ${img.naturalHeight}px`;
  } else if (el) {
    el.textContent = '';
  }
}

/* ========== CANVAS COORDINATE HELPERS ========== */
function canvasToImage(clientX, clientY) {
  const rect = State.canvas.getBoundingClientRect();
  const cx = clientX - rect.left;
  const cy = clientY - rect.top;
  return {
    x: (cx - State.offsetX) / State.scale,
    y: (cy - State.offsetY) / State.scale,
  };
}

/* ========== CANVAS EVENTS ========== */
function bindCanvasEvents() {
  const c = State.canvas;

  // Mouse wheel zoom
  c.addEventListener('wheel', (e) => {
    e.preventDefault();
    const delta = e.deltaY < 0 ? 0.1 : -0.1;
    zoomAt(delta, e.offsetX, e.offsetY);
  }, { passive: false });

  // Mouse down
  c.addEventListener('mousedown', (e) => {
    if (State.processing) return;

    // Middle button or spacebar pan
    if (e.button === 1 || State.tool === 'pan') {
      State.isPanning = true;
      State.panStartX = e.clientX - State.offsetX;
      State.panStartY = e.clientY - State.offsetY;
      c.style.cursor = 'grabbing';
      e.preventDefault();
      return;
    }

    // Left click – Lasso tool
    if (e.button === 0 && State.tool === 'lasso' && !State.lassoClosed) {
      const pt = canvasToImage(e.clientX, e.clientY);
      // Check if near start point to close
      if (State.lassoPoints.length > 2) {
        const start = State.lassoPoints[0];
        const dist = Math.hypot(pt.x - start.x, pt.y - start.y);
        if (dist < 15 / State.scale) {
          closeLasso();
          return;
        }
      }
      pushUndo();
      State.lassoPoints.push(pt);
      State.isDrawing = true;
      render();
    }
  });

  // Mouse move
  c.addEventListener('mousemove', (e) => {
    if (State.isPanning) {
      State.offsetX = e.clientX - State.panStartX;
      State.offsetY = e.clientY - State.panStartY;
      render();
      return;
    }

    // Freehand lasso drawing
    if (State.isDrawing && State.tool === 'lasso' && !State.lassoClosed) {
      const pt = canvasToImage(e.clientX, e.clientY);
      const last = State.lassoPoints[State.lassoPoints.length - 1];
      const dist = Math.hypot(pt.x - last.x, pt.y - last.y);
      if (dist > 3 / State.scale) {
        State.lassoPoints.push(pt);
        render();
      }
    }

    // Update cursor near start point
    if (State.tool === 'lasso' && State.lassoPoints.length > 2 && !State.lassoClosed) {
      const pt = canvasToImage(e.clientX, e.clientY);
      const start = State.lassoPoints[0];
      const dist = Math.hypot(pt.x - start.x, pt.y - start.y);
      c.style.cursor = dist < 15 / State.scale ? 'pointer' : 'crosshair';
    }
  });

  // Mouse up
  c.addEventListener('mouseup', (e) => {
    if (State.isPanning) {
      State.isPanning = false;
      c.style.cursor = State.tool === 'lasso' ? 'crosshair' : 'grab';
    }
    if (State.isDrawing) {
      State.isDrawing = false;
      // Auto-close if enough points drawn freehand
      if (State.lassoPoints.length > 20) {
        const pt = State.lassoPoints[State.lassoPoints.length - 1];
        const start = State.lassoPoints[0];
        const dist = Math.hypot(pt.x - start.x, pt.y - start.y);
        if (dist < 30 / State.scale) {
          closeLasso();
        }
      }
    }
  });

  // Mouse leave
  c.addEventListener('mouseleave', () => {
    State.isPanning = false;
    State.isDrawing = false;
  });

  // Touch events for mobile
  let lastTouchDist = 0;
  c.addEventListener('touchstart', (e) => {
    if (e.touches.length === 2) {
      lastTouchDist = Math.hypot(
        e.touches[0].clientX - e.touches[1].clientX,
        e.touches[0].clientY - e.touches[1].clientY
      );
    } else if (e.touches.length === 1 && State.tool === 'lasso' && !State.lassoClosed) {
      const pt = canvasToImage(e.touches[0].clientX, e.touches[0].clientY);
      pushUndo();
      State.lassoPoints.push(pt);
      State.isDrawing = true;
      render();
    }
    e.preventDefault();
  }, { passive: false });

  c.addEventListener('touchmove', (e) => {
    if (e.touches.length === 2) {
      const dist = Math.hypot(
        e.touches[0].clientX - e.touches[1].clientX,
        e.touches[0].clientY - e.touches[1].clientY
      );
      const delta = (dist - lastTouchDist) * 0.005;
      const cx = (e.touches[0].clientX + e.touches[1].clientX) / 2;
      const cy = (e.touches[0].clientY + e.touches[1].clientY) / 2;
      zoomAt(delta, cx, cy);
      lastTouchDist = dist;
    } else if (State.isDrawing) {
      const pt = canvasToImage(e.touches[0].clientX, e.touches[0].clientY);
      State.lassoPoints.push(pt);
      render();
    }
    e.preventDefault();
  }, { passive: false });

  c.addEventListener('touchend', () => {
    State.isDrawing = false;
  });
}

/* ========== LASSO OPERATIONS ========== */
function closeLasso() {
  State.lassoClosed = true;
  State.isDrawing = false;
  render();
  showToast('Selection closed – ready to remove background', 'info');
}

function undoLasso() {
  if (State.undoStack.length === 0) return;
  State.redoStack.push([...State.lassoPoints]);
  State.lassoPoints = State.undoStack.pop();
  State.lassoClosed = false;
  render();
}

function redoLasso() {
  if (State.redoStack.length === 0) return;
  State.undoStack.push([...State.lassoPoints]);
  State.lassoPoints = State.redoStack.pop();
  render();
}

function clearLasso() {
  pushUndo();
  State.lassoPoints = [];
  State.lassoClosed = false;
  render();
}

function resetLassoState() {
  State.lassoPoints = [];
  State.lassoClosed = false;
  State.undoStack = [];
  State.redoStack = [];
  render();
}

function pushUndo() {
  State.undoStack.push([...State.lassoPoints]);
  State.redoStack = [];
  if (State.undoStack.length > 50) State.undoStack.shift();
}

/* ========== TOAST ========== */
function showToast(msg, type = 'info') {
  const container = document.getElementById('toast-container');
  const toast = document.createElement('div');
  toast.className = `toast ${type}`;
  toast.textContent = msg;
  container.appendChild(toast);
  setTimeout(() => { toast.style.opacity = '0'; setTimeout(() => toast.remove(), 300); }, 3500);
}

/* ========== SESSION SAVE/LOAD ========== */
function saveSession() {
  try {
    const data = {
      lassoPoints: State.lassoPoints,
      lassoClosed: State.lassoClosed,
      scale: State.scale,
      offsetX: State.offsetX,
      offsetY: State.offsetY,
    };
    localStorage.setItem('rembg_session', JSON.stringify(data));
  } catch (e) { /* ignore */ }
}

function loadSession() {
  try {
    const raw = localStorage.getItem('rembg_session');
    if (!raw) return;
    const data = JSON.parse(raw);
    if (data.lassoPoints) State.lassoPoints = data.lassoPoints;
    if (data.lassoClosed) State.lassoClosed = data.lassoClosed;
  } catch (e) { /* ignore */ }
}

// Auto-save every 5 seconds
setInterval(saveSession, 5000);
