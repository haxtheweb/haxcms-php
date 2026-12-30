/**
 * Copyright 2026 The Pennsylvania State University
 * @license Apache-2.0, see LICENSE for full text.
 */
// The quiet check: the browser finds a number that, put after what the server handed out, gives a SHA-256 starting with
// enough zero bits. SHA-256 is written out here because the browser's own needs https, and one call for each try is slower.
const K = new Uint32Array(64);
const START = new Uint32Array(8);
{
  // the first 32 bits of the fractional parts of the cube and square roots of the first primes (FIPS 180-4)
  const part = (x) => ((x - Math.floor(x)) * 4294967296) | 0;
  let at = 0;
  for (let n = 2; at < 64; n++) {
    let prime = true;
    for (let d = 2; d * d <= n; d++) if (n % d === 0) prime = false;
    if (!prime) continue;
    if (at < 8) START[at] = part(Math.sqrt(n));
    K[at++] = part(Math.cbrt(n));
  }
}
const W = new Uint32Array(64);
const turn = (x, n) => (x >>> n) | (x << (32 - n));

/** Work one 64-byte block into the state. */
function block(state, bytes, from) {
  for (let i = 0; i < 16; i++) W[i] = (bytes[from + i * 4] << 24) | (bytes[from + i * 4 + 1] << 16) | (bytes[from + i * 4 + 2] << 8) | bytes[from + i * 4 + 3];
  for (let i = 16; i < 64; i++) {
    const x = W[i - 15];
    const y = W[i - 2];
    W[i] = (W[i - 16] + (turn(x, 7) ^ turn(x, 18) ^ (x >>> 3)) + W[i - 7] + (turn(y, 17) ^ turn(y, 19) ^ (y >>> 10))) | 0;
  }
  let [a, b, c, d, e, f, g, h] = state;
  for (let i = 0; i < 64; i++) {
    const one = (h + (turn(e, 6) ^ turn(e, 11) ^ turn(e, 25)) + ((e & f) ^ (~e & g)) + K[i] + W[i]) | 0;
    const two = ((turn(a, 2) ^ turn(a, 13) ^ turn(a, 22)) + ((a & b) ^ (a & c) ^ (b & c))) | 0;
    h = g;
    g = f;
    f = e;
    e = (d + one) | 0;
    d = c;
    c = b;
    b = a;
    a = (one + two) | 0;
  }
  state[0] += a;
  state[1] += b;
  state[2] += c;
  state[3] += d;
  state[4] += e;
  state[5] += f;
  state[6] += g;
  state[7] += h;
}

/** The first 32 bits of the SHA-256 of start + a number, for one number after another. The part that never changes is worked once. */
function hasher(start) {
  const fixed = new TextEncoder().encode(start);
  const whole = fixed.length - (fixed.length % 64);
  const begun = START.slice();
  for (let at = 0; at < whole; at += 64) block(begun, fixed, at);
  const rest = fixed.length - whole;
  const bytes = new Uint8Array(128);
  const state = new Uint32Array(8);
  return (n) => {
    const digits = String(n);
    const length = rest + digits.length;
    const end = length + 9 > 64 ? 128 : 64;
    bytes.fill(0);
    bytes.set(fixed.subarray(whole));
    for (let i = 0; i < digits.length; i++) bytes[rest + i] = digits.charCodeAt(i);
    bytes[length] = 0x80;
    const bits = (whole + length) * 8;
    for (let i = 0; i < 4; i++) bytes[end - 1 - i] = bits >>> (i * 8);
    state.set(begun);
    for (let at = 0; at < end; at += 64) block(state, bytes, at);
    return state[0];
  };
}
export const firstBits = (text, n) => hasher(text)(n);

/**
 * Work out a check without the page noticing: a few milliseconds at a time.
 * @param {string} check   what the server handed out
 * @param {number} bits    how many zero bits its hash has to start with (at most 24)
 * @param {object} [until] { stopped }: set it to true to give up
 * @returns {Promise<string>}  the check with its number, or "" when it was given up
 */
export async function solve(check, bits, until = {}) {
  const first = hasher(`${check}:`);
  const zero = 32 - Math.min(24, Math.max(0, bits));
  for (let n = 0; !until.stopped; ) {
    const pause = performance.now() + 8;
    do {
      for (let i = 0; i < 200; i++, n++) if (first(n) >>> zero === 0) return `${check}:${n}`;
    } while (performance.now() < pause);
    await new Promise((r) => { setTimeout(r, 0); });
  }
  return "";
}
