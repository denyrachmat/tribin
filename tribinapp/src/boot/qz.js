import qz from 'qz-tray'
import JsBarcode from 'jsbarcode'

// 40 x 20 mm label at 203 dpi, sent as a raw ESC/POS raster (GS v 0).
// Framing/feed values are the ones validated physically on the raw queue:
// 320 x 160 dots of content plus a 24-dot blank tail = 184 dots = 23.0227 mm
// per job, so one job advances exactly one 23 mm label pitch and consecutive
// jobs do not accumulate vertical drift.
const W = 320
const H = 160
const FEED_DOTS = 24
const H_RASTER = H + FEED_DOTS
const WIDTH_BYTES = W / 8

// Label typography, in dots. Content must stay inside H = 160: the 24-dot tail
// is what carries the pitch, so nothing here may grow into it.
const NAME_BASELINE = 25
const NAME_SIZE = 24
const NAME_MIN_SIZE = 12
const BAR_TOP = 30
const BAR_H = 96
const BAR_MAX_W = W - 16
const CODE_BASELINE = 152
const CODE_SIZE = 19

// Horizontal-only nudge: the physical label sits right of the printer origin,
// so the centred layout leaves visibly more blank on the right. Shift every
// drawn element left by the same amount; vertical positions stay untouched.
// ponytail: 6 dots (0.75 mm) is the ceiling while the bars keep their 10-module
// CODE128 quiet zone at the common 2-dot module width (26 - 6 = 20 dots = 10
// modules). Raise only after a physical scan still verifies at a wider shift.
const X_SHIFT = 6

// Queue that passes raw bytes to the device untouched (Generic / Text Only).
// The TSC TTP-244 Pro queue on the same port would re-interpret the stream.
export const RAW_QUEUE = 'RP400-RAW-TEST'

export function pitchMm() {
  return (H_RASTER / 203) * 25.4
}

// Shrink the font until the text fits the label width, so a long item name is
// never clipped at the edges.
function fitFont(ctx, text, maxW, startSize, minSize, weight) {
  let size = startSize
  for (;;) {
    ctx.font = `${weight} ${size}px sans-serif`
    if (ctx.measureText(text).width <= maxW || size <= minSize) return size
    size -= 1
  }
}

export function rasterize(payload, itemName) {
  const cvs = document.createElement('canvas')
  cvs.width = W
  cvs.height = H_RASTER

  const ctx = cvs.getContext('2d')
  if (!ctx) throw new Error('canvas 2d unavailable')

  ctx.fillStyle = '#fff'
  ctx.fillRect(0, 0, W, H_RASTER)
  ctx.fillStyle = '#000'

  // 1. Item name, top line, bold, shrunk to fit.
  const name = String(itemName || '').trim()
  if (name) {
    ctx.textAlign = 'center'
    ctx.textBaseline = 'alphabetic'
    fitFont(ctx, name, W - 16, NAME_SIZE, NAME_MIN_SIZE, 'bold')
    ctx.fillText(name, W / 2 - X_SHIFT, NAME_BASELINE)
  }

  // 2. Barcode, full BAR_H tall and centred. The bar width is chosen so the
  // symbol fits the label at an integer module width: measuring at width 1
  // gives the module count, so the symbol never gets squashed vertically the
  // way a uniform width-fit scale used to.
  const bcCvs = document.createElement('canvas')
  JsBarcode(bcCvs, payload, {
    format: 'CODE128',
    width: 1,
    height: BAR_H,
    displayValue: false,
    margin: 0
  })
  const modules = bcCvs.width
  if (!modules) throw new Error('barcode kosong')
  const barW = Math.max(1, Math.floor(BAR_MAX_W / modules))

  // JsBarcode throws on payloads CODE128 cannot encode, so let the caller
  // surface that as a print failure instead of printing a blank label.
  JsBarcode(bcCvs, payload, {
    format: 'CODE128',
    width: barW,
    height: BAR_H,
    displayValue: false,
    margin: 0
  })
  const bcW = bcCvs.width
  // barW * modules can still exceed the label by < 1 module: crop the quiet
  // margin instead of scaling, so the bars keep full height and correct width.
  const sx = bcW > BAR_MAX_W ? (bcW - BAR_MAX_W) / 2 : 0
  ctx.drawImage(bcCvs, sx, 0, bcW - 2 * sx, BAR_H, (W - (bcW - 2 * sx)) / 2 - X_SHIFT, BAR_TOP, bcW - 2 * sx, BAR_H)

  // 3. Human-readable code, smaller than the name but bold.
  ctx.textAlign = 'center'
  ctx.textBaseline = 'alphabetic'
  fitFont(ctx, payload, W - 16, CODE_SIZE, 10, 'bold')
  ctx.fillText(payload, W / 2 - X_SHIFT, CODE_BASELINE)

  const px = ctx.getImageData(0, 0, W, H_RASTER).data

  // Anything drawn in the 24-dot feed tail would eat the label pitch.
  for (let y = H; y < H_RASTER; y++) {
    for (let x = 0; x < W; x++) {
      const i = (y * W + x) * 4
      const luma = (px[i] * 299 + px[i + 1] * 587 + px[i + 2] * 114) / 1000
      if (luma < 128) throw new Error(`label content overflows into feed row ${y}`)
    }
  }

  const raster = new Uint8Array(WIDTH_BYTES * H_RASTER)

  for (let y = 0; y < H_RASTER; y++) {
    for (let bx = 0; bx < WIDTH_BYTES; bx++) {
      let byte = 0
      for (let bit = 0; bit < 8; bit++) {
        const i = (y * W + bx * 8 + bit) * 4
        const luma = (px[i] * 299 + px[i + 1] * 587 + px[i + 2] * 114) / 1000
        if (luma < 128) byte |= 0x80 >> bit // MSB-first, 1 = black dot
      }
      raster[y * WIDTH_BYTES + bx] = byte
    }
  }

  return raster
}

export function buildFrame(payload, itemName) {
  const raster = rasterize(payload, itemName)
  const frame = new Uint8Array(2 + 8 + raster.length)
  let o = 0
  frame.set([0x1b, 0x40], o); o += 2                                    // ESC @
  frame.set([0x1d, 0x76, 0x30, 0x00], o); o += 4                        // GS v 0
  frame.set([WIDTH_BYTES & 0xff, (WIDTH_BYTES >> 8) & 0xff], o); o += 2 // xL xH
  frame.set([H_RASTER & 0xff, (H_RASTER >> 8) & 0xff], o); o += 2       // yL yH
  frame.set(raster, o)
  // no trailing ESC J / form feed: the 24-dot tail is the last blank rows
  return frame
}

function toBase64(bytes) {
  let s = ''
  const CH = 0x8000
  for (let i = 0; i < bytes.length; i += CH) {
    s += String.fromCharCode(...bytes.subarray(i, i + CH))
  }
  return btoa(s) // one char per byte: no UTF-8 re-encoding
}

export async function ensureConnected() {
  // Reuse the live session: reconnecting per print truncates the spooler buffer
  if (!qz.websocket.isActive()) {
    await qz.websocket.connect()
  }
}

export async function listPrinters() {
  await ensureConnected()
  return qz.printers.find()
}

// One job per physical label: `copies` repeats the whole job, never the frame.
export async function printLabel({ payload, printer, copies, itemName } = {}) {
  if (!payload) {
    throw new Error('printLabel: payload barcode kosong')
  }

  await ensureConnected()

  const target = printer || RAW_QUEUE
  const frame = buildFrame(payload, itemName)
  const base64Payload = toBase64(frame)

  // byte-for-byte round trip before anything leaves the browser
  const back = atob(base64Payload)
  if (back.length !== frame.length) {
    throw new Error(`round-trip length ${back.length} != ${frame.length}`)
  }
  for (let i = 0; i < frame.length; i++) {
    if (back.charCodeAt(i) !== frame[i]) {
      throw new Error(`round-trip mismatch at byte ${i}`)
    }
  }

  const count = Math.max(1, parseInt(copies, 10) || 1)
  const config = qz.configs.create(target, { jobName: `LABEL-${payload}` })
  const data = [{
    type: 'raw',
    format: 'command',
    flavor: 'base64',
    data: base64Payload
  }]

  for (let i = 0; i < count; i++) {
    await qz.print(config, data)
  }

  // No disconnect: the caller prints again on the same session
  return { printer: target, jobs: count, bytes: frame.length, pitchMm: pitchMm() }
}
