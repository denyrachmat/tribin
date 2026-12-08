<template>
  <q-page padding>
    <q-btn color="primary" label="Print Label" @click="handlePrint" />
    <!-- POC ESC/POS GS v 0 — temporary hardware test, delete after verdict -->
    <q-btn
      class="q-ml-md"
      color="deep-orange"
      label="ESC/POS RAW TEST (1 label)"
      :disable="busy"
      :loading="busy"
      @click="handleEscPosTest"
    />
  </q-page>
</template>

<script setup lang="ts">
import { ref } from 'vue'
import { useQuasar } from 'quasar'
import { printLabel } from 'boot/qz'
import qz from 'qz-tray'

const $q = useQuasar()

async function handlePrint() {
  try {
    await printLabel({ payload: '123456789' })
    $q.notify({ type: 'positive', message: 'Print berhasil dikirim' })
  } catch (err: any) {
    console.error(err)
    $q.notify({
      type: 'negative',
      message: err?.message || 'Gagal print'
    })
  }
}

// POC ESC/POS GS v 0 — temporary hardware test, delete after verdict
// Geometry: 40x20 mm @ 203 DPI -> 320x160 dots content, 40 bytes/row.
// Trailing media advancement is carried as BLANK RASTER ROWS, not a trailing
// ESC J: the raw 0x18 byte is dropped in the Generic/Text Only raw path, which
// left consecutive jobs at ~20 mm instead of the intended ~23 mm pitch.
const W = 320
const H = 160 // content height (printed area stays 40x20 mm)
const FEED_DOTS = 24 // 3.003 mm blank tail -> 184 dots total = 23.0227 mm pitch
const H_RASTER = H + FEED_DOTS
const WIDTH_BYTES = W / 8
const busy = ref(false)

function rasterize(): Uint8Array {
  const cvs = document.createElement('canvas')
  cvs.width = W
  cvs.height = H_RASTER
  const ctx = cvs.getContext('2d')
  if (!ctx) throw new Error('canvas 2d unavailable')

  ctx.fillStyle = '#fff'
  ctx.fillRect(0, 0, W, H_RASTER)
  ctx.fillStyle = '#000'
  ctx.textBaseline = 'top'
  ctx.font = 'bold 28px sans-serif'
  ctx.fillText('ESC/POS TEST', 12, 10)

  // visually distinct bar pattern standing in for a CODE128 of 123456789
  const digits = '123456789'
  let x = 16
  for (const ch of digits) {
    const d = Number(ch)
    for (let i = 0; i < 4; i++) {
      const w = 2 + ((d * 7 + i * 3) % 4) * 2
      if (i % 2 === 0) ctx.fillRect(x, 58, w, 68)
      x += w + 2
    }
  }
  ctx.font = '20px sans-serif'
  ctx.fillText(digits, 16, 132)

  const px = ctx.getImageData(0, 0, W, H_RASTER).data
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

  if (raster.length !== WIDTH_BYTES * H_RASTER)
    throw new Error(`raster ${raster.length} != ${WIDTH_BYTES * H_RASTER}`)
  return raster
}

function buildFrame(): Uint8Array {
  const raster = rasterize()
  const frame = new Uint8Array(2 + 8 + raster.length)
  let o = 0
  frame.set([0x1b, 0x40], o); o += 2                                    // ESC @
  frame.set([0x1d, 0x76, 0x30, 0x00], o); o += 4                        // GS v 0
  frame.set([WIDTH_BYTES & 0xff, (WIDTH_BYTES >> 8) & 0xff], o); o += 2 // xL xH = 28 00
  frame.set([H_RASTER & 0xff, (H_RASTER >> 8) & 0xff], o); o += 2       // yL yH = B8 00
  frame.set(raster, o); o += raster.length
  // no trailing ESC J: the 24-dot tail is the last 24 blank raster rows

  if (frame.length !== 2 + 8 + WIDTH_BYTES * H_RASTER)
    throw new Error(`frame ${frame.length} != ${2 + 8 + WIDTH_BYTES * H_RASTER}`)
  if (frame[0] !== 0x1b || frame[1] !== 0x40) throw new Error('bad ESC @')
  if (String.fromCharCode(...frame.subarray(2, 6)) !== '\x1dv0\x00')
    throw new Error('bad GS v 0')
  if (frame[6] !== 0x28 || frame[7] !== 0x00) throw new Error('bad xL xH')
  if (frame[8] !== (H_RASTER & 0xff) || frame[9] !== ((H_RASTER >> 8) & 0xff))
    throw new Error('bad yL yH')
  return frame
}

function toBase64(bytes: Uint8Array): string {
  let s = ''
  const CH = 0x8000
  for (let i = 0; i < bytes.length; i += CH) {
    s += String.fromCharCode(...bytes.subarray(i, i + CH))
  }
  return btoa(s) // one char per byte: no UTF-8 re-encoding
}

async function handleEscPosTest() {
  if (busy.value) return
  busy.value = true
  try {
    const frame = buildFrame()
    const base64Payload = toBase64(frame)

    // byte-for-byte round trip before anything leaves the browser
    const back = atob(base64Payload)
    if (back.length !== frame.length)
      throw new Error(`round-trip length ${back.length} != ${frame.length}`)
    for (let i = 0; i < frame.length; i++) {
      if (back.charCodeAt(i) !== frame[i])
        throw new Error(`round-trip mismatch at byte ${i}`)
    }
    if (base64Payload.length !== 9828)
      throw new Error(`base64 ${base64Payload.length} != 9828`)

    console.log('[ESC/POS TEST] frame bytes:', frame.length)
    console.log(
      `[ESC/POS TEST] raster bytes: ${WIDTH_BYTES * H_RASTER}, widthBytes: ${WIDTH_BYTES}, ` +
      `height: ${H_RASTER} (${H} content + ${FEED_DOTS} blank feed)`
    )
    console.log('[ESC/POS TEST] base64 chars:', base64Payload.length)
    console.log('[ESC/POS TEST] header:', Array.from(frame.slice(0, 10), (b) =>
      b.toString(16).padStart(2, '0')).join(' '))

    const config = qz.configs.create('RP400-RAW-TEST', {
      jobName: 'ESC-POS-GS-V0-TEST'
    })
    const data = [{
      type: 'raw',
      format: 'command',
      flavor: 'base64',
      data: base64Payload
    }]

    await qz.print(config, data)
    $q.notify({ type: 'positive', message: 'ESC/POS RAW job submitted' })
  } catch (err: any) {
    console.error('[ESC/POS TEST] failed:', err)
    $q.notify({
      type: 'negative',
      message: err?.message || 'ESC/POS RAW gagal'
    })
  } finally {
    busy.value = false
  }
}
</script>
