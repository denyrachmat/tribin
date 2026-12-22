<template>
  <q-dialog
    ref="dialogRef"
    @hide="onDialogHide"
    transition-show="slide-up"
    transition-hide="slide-down"
  >
    <q-card class="q-dialog-plugin bg-white" style="width: 900px; max-width: 95vw">
      <q-card-section class="q-pb-xs">
        <div class="text-h6">Batalkan Konfirmasi</div>
        <div class="text-caption text-grey-8">
          {{ docNo }} terdiri dari {{ rows.length }} dokumen. Pilih SO/SJ mana yang
          konfirmasinya dibatalkan — hanya baris yang dicentang yang dikembalikan
          ke Outgoing Confirmation.
        </div>
      </q-card-section>

      <q-separator />

      <q-list separator>
        <q-item
          v-for="r in rows"
          :key="r.TDLVORD_DLVCD"
          :class="r.can_cancel ? '' : 'bg-grey-2'"
        >
          <q-item-section avatar>
            <q-checkbox
              v-model="picked"
              :val="r.TDLVORD_DLVCD"
              :disable="!r.can_cancel"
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
                  :color="r.can_cancel ? 'orange-8' : 'grey-6'"
                  :label="r.can_cancel ? 'Dikonfirmasi' : 'Belum dikonfirmasi'"
                />
                <div class="text-caption text-grey-8 q-mt-xs">
                  {{ r.reason }}
                </div>
              </div>
            </div>
          </q-item-section>
        </q-item>
      </q-list>

      <q-card-actions align="right">
        <q-btn flat label="Batal" color="grey-8" v-close-popup />
        <q-btn
          unelevated
          label="Batalkan yang dipilih"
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

defineProps({
  rows: { type: Array, default: () => [] },
  docNo: { type: String, default: "" },
});

defineEmits([...useDialogPluginComponent.emits]);

const { dialogRef, onDialogHide, onDialogOK } = useDialogPluginComponent();

const picked = ref([]);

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
