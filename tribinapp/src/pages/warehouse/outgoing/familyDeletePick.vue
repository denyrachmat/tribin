<template>
  <q-dialog
    ref="dialogRef"
    @hide="onDialogHide"
    transition-show="slide-up"
    transition-hide="slide-down"
  >
    <q-card class="q-dialog-plugin bg-white" style="width: 900px; max-width: 95vw">
      <q-card-section class="q-pb-xs">
        <div class="text-h6">Hapus Dokumen Pengiriman</div>
        <div class="text-caption text-grey-8">
          {{ docNo }} terdiri dari {{ rows.length }} dokumen. Pilih SO/SJ mana yang
          dihapus — hanya baris yang dicentang yang ikut terhapus.
        </div>
      </q-card-section>

      <q-separator />

      <q-list separator>
        <q-item
          v-for="r in rows"
          :key="r.TDLVORD_DLVCD"
          :class="r.can_delete ? '' : 'bg-grey-2'"
        >
          <q-item-section avatar>
            <q-checkbox
              v-model="picked"
              :val="r.TDLVORD_DLVCD"
              :disable="!r.can_delete"
            />
          </q-item-section>

          <q-item-section>
            <div class="row q-col-gutter-sm text-caption text-grey-7">
              <div class="col-3">Dokumen</div>
              <div class="col-2">Tanggal</div>
              <div class="col-3">Invoice</div>
              <div class="col-4">Status</div>
            </div>
            <div class="row q-col-gutter-sm text-body2 items-center">
              <div class="col-3 ellipsis" :title="r.TDLVORD_DLVCD">
                {{ r.TDLVORD_DLVCD }}
              </div>
              <div class="col-2">{{ dt(r.TDLVORD_ISSUDT) }}</div>
              <div class="col-3 ellipsis" :title="r.TDLVORD_INVCD">
                {{ r.TDLVORD_INVCD || "-" }}
              </div>
              <div class="col-4">
                <q-badge
                  :color="r.can_delete ? 'teal' : 'red-8'"
                  :label="statusLabel(r)"
                />
                <div class="text-caption text-grey-8 q-mt-xs">
                  {{ r.reason }}
                </div>
                <q-badge
                  v-for="b in r.banks || []"
                  :key="b"
                  color="orange-8"
                  class="q-mt-xs q-mr-xs"
                  :label="b"
                />
              </div>
            </div>
          </q-item-section>
        </q-item>
      </q-list>

      <q-card-actions align="right">
        <q-btn flat label="Batal" color="grey-8" v-close-popup />
        <q-btn
          unelevated
          label="Hapus yang dipilih"
          color="negative"
          :disable="picked.length === 0"
          @click="onDialogOK(picked)"
        />
      </q-card-actions>
    </q-card>
  </q-dialog>
</template>

<script setup>
import { ref } from "vue";
import { useDialogPluginComponent } from "quasar";

const props = defineProps({
  rows: { type: Array, default: () => [] },
  docNo: { type: String, default: "" },
});

defineEmits([...useDialogPluginComponent.emits]);

const { dialogRef, onDialogHide, onDialogOK } = useDialogPluginComponent();

const picked = ref([]);

// Short status badge; the full explanation sits underneath in `reason`.
// Mirrors the backend order: a real receipt wins over the parent rule.
const statusLabel = (r) => {
  if (String(r.TDLVORD_REC_NO || "").trim() !== "") return "Sudah dikonfirmasi";
  if ((r.children || []).length) return "Induk — masih punya anak";
  return "Belum dikonfirmasi";
};

// yyyy-mm-dd -> "31 Jan 2025"; already-formatted values pass through.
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
