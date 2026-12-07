// 3D hands. One artist-made, rigged hand model (assets/models/hand.glb, see LICENSE-hand.txt) is
// posed by bending its finger joints and drawn with WebGL in the player's colour (the CSS variable
// --c). One hidden WebGL canvas draws for all hands; each hand on the page is a small 2D canvas.
const RPS_HANDS = (function () {
  'use strict';
  const W = 256, H = 288;

  /* ── Poses ────────────────────────────────────────────────── */
  // Degrees. Per finger: bend at knuckle, middle joint, end joint, and spread. Thumb: three turns of
  // its base, then the bend of the two joints. View: turn, tilt, roll, height, size.
  const open = [0, 0, 0, 0], curl = [82, 100, 70, 0];
  const spread = (finger, deg) => [finger[0], finger[1], finger[2], deg];
  const pose = (thumb, index, middle, ring, pinky, view) => [...thumb, ...index, ...middle, ...ring, ...pinky, ...view];
  const THUMB = { open: [0, 0, 0, 0, 0], tucked: [28, -26, 0, 45, 50], up: [-6, 6, 0, -10, -14], rest: [8, -8, 0, 18, 20] };

  const POSES = {
    neutral: pose(THUMB.tucked, [0, 4, 2, 0], curl, curl, curl, [-15, 0, 0, 0, 1]),
    ready: pose(THUMB.up, curl, curl, curl, curl, [-22, 0, 62, 0, 0.94]),
    rock: pose(THUMB.tucked, curl, curl, curl, curl, [-32, 10, 6, 0.03, 1.12]),
    paper: pose(THUMB.open, spread(open, 5), spread(open, 0), spread(open, -5), spread(open, -10), [-12, 0, 0, 0, 1]),
    scissors: pose([26, -30, 0, 40, 40], spread(open, 12), spread(open, -12), curl, curl, [-18, 0, 4, 0, 1]),
  };

  // Poses used only while moving.
  const edit = (base, changes) => {
    const p = POSES[base].slice();
    for (const k in changes) changes[k].forEach((v, i) => { p[Number(k) + i] = v; });
    return p;
  };
  const AT = { thumb: 0, index: 5, middle: 9, ring: 13, pinky: 17, view: 21 };
  const MOVES = {
    pumpUp: edit('rock', { [AT.view]: [-28, -18, 12, 0.18, 1.02] }),
    pumpDown: edit('rock', { [AT.view]: [-28, 24, -8, -0.04, 1.08] }),
    snipOpen: edit('scissors', { [AT.index]: [0, 0, 0, 22], [AT.middle]: [0, 0, 0, -22] }),
    snipShut: edit('scissors', { [AT.index]: [0, 0, 0, -2], [AT.middle]: [0, 0, 0, 2] }),
    windUp: edit('rock', { [AT.view]: [-40, -45, 25, 0.16, 1.12] }),
    slam: edit('rock', { [AT.view]: [-20, 55, -10, 0, 1.18] }),
    stretch: edit('paper', { [AT.thumb]: [-8, 12], [AT.index]: [-8, 0, 0, 14], [AT.middle]: [-8, 0, 0, 2], [AT.ring]: [-8, 0, 0, -12], [AT.pinky]: [-8, 0, 0, -25] }),
    wrap: edit('paper', { [AT.index]: [45, 35, 25, 4], [AT.middle]: [48, 38, 25, 0], [AT.ring]: [50, 40, 25, -4], [AT.pinky]: [52, 42, 25, -8], [AT.view]: [165, 30, 0, 0, 1.15] }),
    flail: edit('paper', { [AT.index]: [-20, 10, 0, 28], [AT.middle]: [40, 20, 0, 8], [AT.ring]: [-15, 30, 0, -18], [AT.pinky]: [50, 20, 0, -32], [AT.view]: [-12, -10, 22, 0, 0.92] }),
    limp: edit('paper', { [AT.thumb]: [15, -10, 0, 30, 30], [AT.index]: [45, 55, 40, 3], [AT.middle]: [55, 60, 40, 0], [AT.ring]: [60, 65, 40, -3], [AT.pinky]: [65, 70, 40, -6], [AT.view]: [-12, 35, -35, -0.15, 0.9] }),
    buckle: edit('scissors', { [AT.index]: [75, 20, 0, 30], [AT.middle]: [85, 10, 0, -30], [AT.view]: [-18, 40, 15, -0.2, 0.85] }),
    squeeze: edit('rock', { [AT.index]: [90, 112, 80, 0], [AT.middle]: [90, 112, 80, 0], [AT.view]: [-32, 10, -20, 0, 0.84] }),
    shiver: edit('rock', { [AT.view]: [-32, 10, 24, 0, 0.88] }),
    shrugL: edit('paper', { [AT.index]: [25, 20, 10, 8], [AT.ring]: [25, 20, 10, -8], [AT.view]: [-40, 0, 18, 0, 1] }),
    shrugR: edit('paper', { [AT.middle]: [25, 20, 10, 0], [AT.pinky]: [25, 20, 10, -12], [AT.view]: [20, 0, -18, 0, 1] }),
    tap: edit('ready', { [AT.thumb]: [8, -4, 0, 24, 30] }),
  };
  const poseOf = (name) => POSES[name] || MOVES[name];

  /* ── Small 3D maths: quaternions [x, y, z, w] ─────────────── */
  const sub = (a, b) => [a[0] - b[0], a[1] - b[1], a[2] - b[2]];
  const add = (a, b) => [a[0] + b[0], a[1] + b[1], a[2] + b[2]];
  const scale = (a, s) => [a[0] * s, a[1] * s, a[2] * s];
  const dot = (a, b) => a[0] * b[0] + a[1] * b[1] + a[2] * b[2];
  const cross = (a, b) => [a[1] * b[2] - a[2] * b[1], a[2] * b[0] - a[0] * b[2], a[0] * b[1] - a[1] * b[0]];
  const unit = (a) => scale(a, 1 / Math.hypot(...a));
  const qmul = (a, b) => [
    a[3] * b[0] + a[0] * b[3] + a[1] * b[2] - a[2] * b[1],
    a[3] * b[1] - a[0] * b[2] + a[1] * b[3] + a[2] * b[0],
    a[3] * b[2] + a[0] * b[1] - a[1] * b[0] + a[2] * b[3],
    a[3] * b[3] - a[0] * b[0] - a[1] * b[1] - a[2] * b[2],
  ];
  const turn = (q, v) => { const u = [q[0], q[1], q[2]], t = scale(cross(u, v), 2); return add(add(v, scale(t, q[3])), cross(u, t)); };
  const axisAngle = (axis, deg) => { const h = (deg * Math.PI) / 360; return [...scale(axis, Math.sin(h)), Math.cos(h)]; };

  /* ── The model ────────────────────────────────────────────── */
  // Joints in the file: 0 wrist, 1-4 thumb, then index, middle, ring and pinky with 5 each. In the
  // model's own axes a joint's bone runs along -Z and +Y is the back of the hand.
  let model = null, gl = null, uniforms = null, glCanvas = null, failed = false;

  function parse(buffer) {
    const view = new DataView(buffer);
    const jsonLength = view.getUint32(12, true);
    const json = JSON.parse(new TextDecoder().decode(new Uint8Array(buffer, 20, jsonLength)));
    const start = 20 + jsonLength + 8;
    const types = { 5121: Uint8Array, 5123: Uint16Array, 5126: Float32Array };
    const sizes = { SCALAR: 1, VEC2: 2, VEC3: 3, VEC4: 4, MAT4: 16 };
    const read = (index) => {
      const a = json.accessors[index];
      const offset = start + (json.bufferViews[a.bufferView].byteOffset || 0) + (a.byteOffset || 0);
      const T = types[a.componentType];
      return new T(buffer.slice(offset, offset + a.count * sizes[a.type] * T.BYTES_PER_ELEMENT));
    };
    const primitive = json.meshes[0].primitives[0];
    const joints = json.skins[0].joints.map((n) => ({ p: json.nodes[n].translation, q: json.nodes[n].rotation }));
    const wrist = joints[0];
    const up = unit(sub(joints[11].p, wrist.p));
    const palm = turn(wrist.q, [0, -1, 0]);
    const front = unit(sub(palm, scale(up, dot(palm, up))));
    return {
      position: read(primitive.attributes.POSITION),
      normal: read(primitive.attributes.NORMAL),
      joint: read(primitive.attributes.JOINTS_0),
      weight: read(primitive.attributes.WEIGHTS_0),
      index: read(primitive.indices),
      joints,
      basis: [cross(up, front), up, front], // screen right, up, towards you
      pivot: add(wrist.p, scale(sub(joints[14].p, wrist.p), 0.47)),
    };
  }

  /** Every joint's movement from the model's rest shape, as turn + shift. */
  function skeleton(p) {
    const turns = new Float32Array(25 * 4), shifts = new Float32Array(25 * 3);
    const set = (j, q, t) => { turns.set(q, j * 4); shifts.set(t, j * 3); };
    // A joint follows its parent and then turns around itself, about its own axes.
    const bend = (j, parent, x, y, z) => {
      const joint = model.joints[j];
      let local = [0, 0, 0, 1];
      [[[0, 1, 0], y], [[0, 0, 1], z], [[1, 0, 0], -x]].forEach(([axis, deg]) => {
        if (deg) local = qmul(local, axisAngle(turn(joint.q, axis), deg));
      });
      const next = { q: qmul(parent.q, local), t: add(turn(parent.q, sub(joint.p, turn(local, joint.p))), parent.t) };
      set(j, next.q, next.t);
      return next;
    };
    const rest = { q: [0, 0, 0, 1], t: [0, 0, 0] };
    set(0, rest.q, rest.t);
    let at = bend(1, rest, p[0], p[1], p[2]);
    at = bend(2, at, p[3], 0, 0);
    at = bend(3, at, p[4], 0, 0);
    set(4, at.q, at.t);
    [AT.index, AT.middle, AT.ring, AT.pinky].forEach((o, f) => {
      const first = 5 + f * 5;
      let link = bend(first, rest, 0, 0, 0);
      link = bend(first + 1, link, p[o], p[o + 3], 0);
      link = bend(first + 2, link, p[o + 1], 0, 0);
      link = bend(first + 3, link, p[o + 2], 0, 0);
      set(first + 4, link.q, link.t);
    });
    return { turns, shifts };
  }

  /* ── Drawing ──────────────────────────────────────────────── */
  const VERTEX = `
    attribute vec3 position, normal; attribute vec4 joint, weight;
    uniform vec4 turns[25]; uniform vec3 shifts[25];
    uniform mat3 view; uniform vec3 pivot; uniform float size, lift; uniform mediump float edge;
    varying vec3 n;
    vec3 rot(vec4 q, vec3 v) { vec3 t = 2.0 * cross(q.xyz, v); return v + q.w * t + cross(q.xyz, t); }
    void main() {
      vec3 p = vec3(0.0), m = vec3(0.0);
      for (int i = 0; i < 4; i++) {
        int j = int(joint[i]);
        p += weight[i] * (rot(turns[j], position) + shifts[j]);
        m += weight[i] * rot(turns[j], normal);
      }
      n = view * normalize(m);
      vec3 s = view * (p + normalize(m) * edge - pivot) * size;
      gl_Position = vec4(s.x / 0.115 * ${(H / W).toFixed(4)}, s.y / 0.115 + lift, -s.z / 0.4, 1.0);
    }`;
  // Soft light from the upper left, a glossy spot and a bright rim; the outline pass is flat and dark.
  const FRAGMENT = `
    precision mediump float;
    uniform vec3 color; uniform float edge;
    varying vec3 n;
    void main() {
      if (edge > 0.0) { gl_FragColor = vec4(color * 0.22, 1.0); return; }
      vec3 m = normalize(gl_FrontFacing ? n : -n);
      vec3 light = normalize(vec3(-0.5, 0.65, 0.6));
      float wrap = dot(m, light) * 0.5 + 0.5;
      vec3 c = color * (0.34 + 0.86 * wrap * wrap);
      c += vec3(0.35) * pow(max(dot(m, normalize(light + vec3(0.0, 0.0, 1.0))), 0.0), 28.0);
      c += mix(color, vec3(1.0), 0.6) * pow(1.0 - max(m.z, 0.0), 3.0) * 0.45;
      if (!gl_FrontFacing) c = color * 0.4;
      gl_FragColor = vec4(c, 1.0);
    }`;

  function initGl() {
    gl = glCanvas.getContext('webgl', { antialias: true, premultipliedAlpha: true });
    if (!gl) throw new Error('no WebGL');
    const program = gl.createProgram();
    [[gl.VERTEX_SHADER, VERTEX], [gl.FRAGMENT_SHADER, FRAGMENT]].forEach(([type, source]) => {
      const shader = gl.createShader(type);
      gl.shaderSource(shader, source);
      gl.compileShader(shader);
      if (!gl.getShaderParameter(shader, gl.COMPILE_STATUS)) throw new Error(gl.getShaderInfoLog(shader));
      gl.attachShader(program, shader);
    });
    gl.linkProgram(program);
    if (!gl.getProgramParameter(program, gl.LINK_STATUS)) throw new Error(gl.getProgramInfoLog(program));
    gl.useProgram(program);
    [['position', 3, gl.FLOAT], ['normal', 3, gl.FLOAT], ['joint', 4, gl.UNSIGNED_BYTE], ['weight', 4, gl.FLOAT]].forEach(([name, size, type]) => {
      const at = gl.getAttribLocation(program, name);
      gl.bindBuffer(gl.ARRAY_BUFFER, gl.createBuffer());
      gl.bufferData(gl.ARRAY_BUFFER, model[name], gl.STATIC_DRAW);
      gl.enableVertexAttribArray(at);
      gl.vertexAttribPointer(at, size, type, false, 0, 0);
    });
    gl.bindBuffer(gl.ELEMENT_ARRAY_BUFFER, gl.createBuffer());
    gl.bufferData(gl.ELEMENT_ARRAY_BUFFER, model.index, gl.STATIC_DRAW);
    uniforms = {};
    ['turns', 'shifts', 'view', 'pivot', 'size', 'lift', 'edge', 'color'].forEach((u) => { uniforms[u] = gl.getUniformLocation(program, u); });
    gl.enable(gl.DEPTH_TEST);
    gl.viewport(0, 0, W, H);
    gl.uniform3fv(uniforms.pivot, model.pivot);
  }

  function paint(hand) {
    const ctx = hand.canvas.getContext('2d');
    const hex = getComputedStyle(hand.canvas).getPropertyValue('--c').trim() || '#B7E4C7';
    hand.color = hex;
    if (failed) { // No WebGL: an emoji still tells the game.
      ctx.clearRect(0, 0, W, H);
      ctx.fillStyle = hex;
      ctx.beginPath(); ctx.arc(W / 2, H / 2, 110, 0, 7); ctx.fill();
      ctx.font = '130px sans-serif'; ctx.textAlign = 'center'; ctx.textBaseline = 'middle'; ctx.fillStyle = '#000';
      ctx.fillText({ neutral: '☝', ready: '👍', rock: '✊', paper: '✋', scissors: '✌' }[hand.base], W / 2, H / 2);
      return;
    }
    if (!model || gl.isContextLost()) return;
    const p = hand.now;
    const [yaw, pitch, roll, lift, size] = p.slice(AT.view);
    const spin = qmul(axisAngle([0, 0, 1], roll), qmul(axisAngle([1, 0, 0], pitch), axisAngle([0, 1, 0], yaw)));
    const view = new Float32Array(9);
    for (let col = 0; col < 3; col++) view.set(turn(spin, [model.basis[0][col], model.basis[1][col], model.basis[2][col]]), col * 3);
    const bones = skeleton(p);
    gl.clearColor(0, 0, 0, 0);
    gl.clear(gl.COLOR_BUFFER_BIT | gl.DEPTH_BUFFER_BIT);
    gl.uniform4fv(uniforms.turns, bones.turns);
    gl.uniform3fv(uniforms.shifts, bones.shifts);
    gl.uniformMatrix3fv(uniforms.view, false, view);
    gl.uniform1f(uniforms.size, size);
    gl.uniform1f(uniforms.lift, lift);
    gl.uniform3fv(uniforms.color, [1, 3, 5].map((i) => parseInt(hex.slice(i, i + 2), 16) / 255));
    gl.enable(gl.CULL_FACE); // outline: the back faces of a slightly fatter hand
    gl.cullFace(gl.FRONT);
    gl.uniform1f(uniforms.edge, 0.0017);
    gl.drawElements(gl.TRIANGLES, model.index.length, gl.UNSIGNED_SHORT, 0);
    gl.disable(gl.CULL_FACE);
    gl.uniform1f(uniforms.edge, 0);
    gl.drawElements(gl.TRIANGLES, model.index.length, gl.UNSIGNED_SHORT, 0);
    ctx.clearRect(0, 0, W, H);
    ctx.drawImage(glCanvas, 0, 0);
  }

  /* ── Movement ─────────────────────────────────────────────── */
  const hands = new WeakMap(); // canvas -> {canvas, base, now, from, queue, start}
  const moving = new Set();
  let frame = 0;

  const ease = (t) => (t < 0.5 ? 4 * t * t * t : 1 - Math.pow(-2 * t + 2, 3) / 2);
  // Fingers follow each other a little instead of moving as one block.
  const lag = (i) => (i < AT.index || i >= AT.view ? 0 : Math.floor((i - AT.index) / 4) * 0.07 + 0.02);

  function tick(time) {
    frame = 0;
    moving.forEach((hand) => {
      const step = hand.queue[0];
      if (!step || !hand.canvas.isConnected) { moving.delete(hand); return; }
      if (hand.start === null) { hand.start = time; hand.from = hand.now.slice(); }
      const t = Math.max(0, time - hand.start - step.wait) / step.ms;
      if (time - hand.start < step.wait) return;
      const to = poseOf(step.pose);
      hand.now = hand.from.map((v, i) => v + (to[i] - v) * ease(Math.min(1, Math.max(0, (t - lag(i)) / (1 - 0.25)))));
      paint(hand);
      if (t >= 1) {
        hand.queue.shift();
        if (step.again) hand.queue.push(step);
        hand.start = null;
      }
    });
    if (moving.size) frame = requestAnimationFrame(tick);
  }

  function run(hand, steps) {
    hand.queue = steps;
    hand.start = null;
    moving.add(hand);
    if (!frame) frame = requestAnimationFrame(tick);
  }

  const step = ([name, ms, wait, again]) => ({ pose: name, ms, wait: wait || 0, again: !!again });
  // A hand waiting for the others taps its thumb now and then.
  const idle = (name) => (name === 'ready' ? [step(['tap', 220, 1400, true]), step(['ready', 320, 0, true])] : []);
  const still = window.matchMedia('(prefers-reduced-motion: reduce)').matches;

  /** A new canvas showing $name. */
  function create(name) {
    const canvas = document.createElement('canvas');
    canvas.width = W;
    canvas.height = H;
    canvas.className = 'hand3d';
    canvas.setAttribute('aria-hidden', 'true');
    hands.set(canvas, { canvas, base: name, now: POSES[name].slice(), queue: [], start: null });
    live.add(canvas);
    return canvas;
  }

  /** Moves the fingers into $name (and repaints when the colour changed). */
  function set(canvas, name) {
    const hand = hands.get(canvas);
    if (hand.base !== name) {
      hand.base = name;
      if (still || failed) { hand.queue = []; hand.now = POSES[name].slice(); paint(hand); }
      else run(hand, [step([name, 420]), ...idle(name)]);
    } else if (hand.color !== getComputedStyle(canvas).getPropertyValue('--c').trim()) paint(hand);
  }

  /** Plays [pose, ms, wait] steps and ends in the hand's own pose. */
  function act(canvas, steps) {
    const hand = hands.get(canvas);
    if (still || failed) return;
    run(hand, [...steps.map(step), step([hand.base, 350])]);
  }

  /* ── Loading ──────────────────────────────────────────────── */
  const live = new Set(); // every canvas made, to paint once the model has arrived
  function paintAll() {
    live.forEach((canvas) => {
      if (canvas.isConnected) paint(hands.get(canvas)); else live.delete(canvas);
    });
  }

  fetch('/assets/models/hand.glb')
    .then((res) => { if (!res.ok) throw new Error('model ' + res.status); return res.arrayBuffer(); })
    .then((buffer) => {
      glCanvas = document.createElement('canvas');
      glCanvas.width = W;
      glCanvas.height = H;
      glCanvas.addEventListener('webglcontextlost', (e) => e.preventDefault());
      glCanvas.addEventListener('webglcontextrestored', () => { initGl(); paintAll(); });
      model = parse(buffer);
      initGl();
    })
    .catch((e) => { failed = true; console.warn('3D hands off:', e.message); })
    .then(paintAll);

  function crown() {
    const NS = 'http://www.w3.org/2000/svg';
    const el = document.createElementNS(NS, 'svg');
    el.setAttribute('viewBox', '0 0 40 28');
    el.setAttribute('class', 'crown');
    el.setAttribute('aria-hidden', 'true');
    const path = document.createElementNS(NS, 'path');
    path.setAttribute('d', 'M3 25 L2 6 L12 14 L20 2 L28 14 L38 6 L37 25 Z');
    el.append(path);
    return el;
  }

  return { create, set, act, crown };
})();
