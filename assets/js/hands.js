// Cartoon hands drawn as SVG, filled with the player's colour (the CSS variable --c). Each part is a
// thick line with round ends: [x1, y1, x2, y2, width]. Parts are painted in order, each with a dark
// edge, so fingers stay apart.
const RPS_HANDS = (function () {
  'use strict';
  const NS = 'http://www.w3.org/2000/svg';
  const wrist = [50, 82, 50, 94, 30];
  const palm = [50, 62, 50, 70, 42];
  const curled = (x, y) => [x, y, x, y + 9, 13];
  const POSES = {
    // Neutral: index finger pointing up, nothing chosen.
    neutral: [wrist, curled(52, 50), curled(63, 53), curled(72, 58), palm, [39, 60, 39, 15, 14], [28, 70, 53, 64, 13]],
    // Chosen and waiting for the rest: thumbs up.
    ready: [wrist, palm, [34, 56, 32, 24, 15], [42, 50, 72, 50, 13], [42, 62, 74, 62, 13], [42, 74, 70, 74, 13], [44, 85, 63, 85, 11]],
    rock: [wrist, palm, curled(31, 42), curled(44, 38), curled(57, 39), curled(70, 44), [27, 68, 55, 62, 14]],
    paper: [wrist, [33, 62, 29, 22, 13], [45, 60, 43, 12, 13], [56, 60, 57, 14, 13], [67, 64, 72, 28, 13], palm, [32, 74, 14, 52, 13]],
    scissors: [wrist, curled(61, 54), curled(71, 59), palm, [41, 60, 26, 15, 14], [52, 60, 63, 13, 14], [29, 71, 60, 66, 13]],
  };

  function line(p, cls, width) {
    const el = document.createElementNS(NS, 'line');
    ['x1', 'y1', 'x2', 'y2'].forEach((k, i) => el.setAttribute(k, p[i]));
    el.setAttribute('stroke-width', width);
    el.setAttribute('class', cls);
    return el;
  }

  function svg(pose) {
    const el = document.createElementNS(NS, 'svg');
    el.setAttribute('viewBox', '0 0 100 112');
    el.setAttribute('class', 'hand-svg hand-svg--' + pose);
    el.setAttribute('aria-hidden', 'true');
    POSES[pose].forEach((p) => el.append(line(p, 'hand-edge', p[4] + 4), line(p, 'hand-fill', p[4])));
    return el;
  }

  function crown() {
    const el = document.createElementNS(NS, 'svg');
    el.setAttribute('viewBox', '0 0 40 28');
    el.setAttribute('class', 'crown');
    el.setAttribute('aria-hidden', 'true');
    const path = document.createElementNS(NS, 'path');
    path.setAttribute('d', 'M3 25 L2 6 L12 14 L20 2 L28 14 L38 6 L37 25 Z');
    el.append(path);
    return el;
  }

  return { svg, crown };
})();
