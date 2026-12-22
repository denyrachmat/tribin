<template>
  <q-dialog
    ref="dialogRef"
    @hide="onDialogHide"
    transition-show="slide-up"
    transition-hide="slide-down"
  >
    <q-card class="q-dialog-plugin bg-white" style="width: 900px; max-width: 95vw">
      <q-card-section class="q-pb-xs">
        <div class="text-h6">Pilih Dokumen Keluar</div>
        <div class="text-caption text-grey-8">
          {{ docNo }} punya {{ rows.length }} dokumen yang belum dikonfirmasi. Pilih
          DO mana yang mau dikonfirmasi sekarang.
        </div>
      </q-card-section>

      <q-separator />

      <q-list separator>
        <q-item
          v-for="r in rows"
          :key="r.TDLVORD_DLVCD"
          clickable
          v-close-popup
          @click="onDialogOK(r.TDLVORD_DLVCD)"
        >
          <q-item-section>
            <div class="row q-col-gutter-sm text-caption text-grey-7">
              <div class="col-3">Dokumen</div>
              <div class="col-2">Tanggal</div>
              <div class="col-4">Invoice</div>
              <div class="col-1">Baris</div>
              <div class="col-2">SO</div>
            </div>
            <div class="row q-col-gutter-sm text-body2 items-center">
              <div class="col-3 ellipsis" :title="r.TDLVORD_DLVCD">
                {{ r.TDLVORD_DLVCD }}
              </div>
              <div class="col-2">{{ dt(r.TDLVORD_ISSUDT) }}</div>
              <div class="col-4 ellipsis" :title="r.TDLVORD_INVCD">
                {{ r.TDLVORD_INVCD || "-" }}
              </div>
              <div class="col-1">{{ r.OPEN_LINES }}</div>
              <div class="col-2 ellipsis" :title="r.TDLVORD_SLOC">
                {{ r.TDLVORD_SLOC || "-" }}
              </div>
            </div>
          </q-item-section>
        </q-item>
      </q-list>

      <q-card-actions align="right">
        <q-btn flat label="Batal" color="grey-8" v-close-popup />
      </q-card-actions>
    </q-card>
  </q-dialog>
</template>

<script setup>
import { useDialogPluginComponent } from "quasar";

defineProps({
  rows: { type: Array, default: () => [] },
  docNo: { type: String, default: "" },
});

defineEmits([...useDialogPluginComponent.emits]);

const { dialogRef, onDialogHide, onDialogOK } = useDialogPluginComponent();

const dt = (v) => {
  if (!v) return "-";
  const d = new Date(String(v).slice(0, 10));
  if (Number.isNaN(d.getTime())) return String(v).slice(0, 10);
  return d.toLocaleDateString("en-GB", {
    day: "2-digit",
    month: "short",
    year: "numeric",
  });
};
</script>
