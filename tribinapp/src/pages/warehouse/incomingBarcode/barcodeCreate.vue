<template>
  <q-dialog
    ref="dialogRef"
    @hide="onDialogHide"
    transition-show="slide-up"
    transition-hide="slide-down"
    full-width
    persistent
  >
    <q-card class="q-dialog-plugin bg-white q-pa-sm">
      <q-card-section>
        <div class="text-h6">Create New Barcode</div>
      </q-card-section>

      <q-card-section class="q-pa-sm">
        <!-- Source identity is read-only: it arrives from the pool picker and
             names stock that already exists. It is never typed by the
             operator, and it is not the generated barcode. -->
        <q-card flat bordered class="q-pa-sm q-mb-md bg-grey-2">
          <div class="row q-col-gutter-sm">
            <div class="col-12 col-md-6">
              <div class="text-caption text-grey-8">Dokumen Sumber</div>
              <div class="text-body2 text-weight-medium">{{ source_docno }}</div>
            </div>
            <div class="col-12 col-md-6">
              <div class="text-caption text-grey-8">Form Sumber</div>
              <div class="text-body2 text-weight-medium">{{ source_form }}</div>
            </div>
            <div class="col-12 col-md-6">
              <div class="text-caption text-grey-8">Item</div>
              <div class="text-body2 text-weight-medium">
                {{ item_code }}<span v-if="item_name"> — {{ item_name }}</span>
              </div>
            </div>
            <div class="col-12 col-md-6">
              <div class="text-caption text-grey-8">Lokasi</div>
              <div class="text-body2 text-weight-medium">{{ location }}</div>
            </div>
          </div>
        </q-card>

        <!-- Destination preview only. The barcode string is rendered
             server-side from GEN_REF_BCGENCODE; allocation happens in
             saveDirectBarcode. This value is never sent as source_docno. -->
        <q-card flat bordered class="q-pa-sm q-mb-md bg-grey-2">
          <div class="text-caption text-grey-8">Barcode Baru (tujuan)</div>
          <div class="text-body2 text-weight-medium">
            <span v-if="nextBarcode">{{ nextBarcode }}</span>
            <span v-else class="text-grey-6">
              {{ loadingBarcode ? "Memuat…" : "—" }}
            </span>
          </div>
        </q-card>

        <div class="row">
          <div class="col">
            <q-input
              type="number"
              dense
              outlined
              v-model.number="quantity"
              label="Quantity"
              :min="0"
              :max="max_qty"
              :error="quantityError !== ''"
              :error-message="quantityError"
              :hint="`Tersedia: ${max_qty}`"
              @update:model-value="onQuantityChange"
            />
          </div>
        </div>
      </q-card-section>

      <q-card-actions align="right">
        <q-btn
          label="OK"
          color="primary"
          @click="onSubmitData()"
          :disable="stateSubmit"
          :loading="loading"
        />
        <q-btn flat label="Cancel" color="red" @click="onDialogCancel" />
      </q-card-actions>
    </q-card>
  </q-dialog>
</template>
<script setup>
import { computed, onMounted, ref } from "vue";
import { api_web } from "boot/axios";
import { useQuasar, useDialogPluginComponent } from "quasar";

const props = defineProps({
  source_docno: { type: String, required: true },
  source_form: { type: String, required: true },
  item_code: { type: String, required: true },
  item_name: { type: String, default: "" },
  location: { type: String, default: "WH1" },
  // UX information only. The backend re-checks the locked pool on submit.
  max_qty: { type: [Number, String], default: 0 },
});

defineEmits([...useDialogPluginComponent.emits]);

const { dialogRef, onDialogHide, onDialogOK, onDialogCancel } =
  useDialogPluginComponent();

const $q = useQuasar();

// Starts empty (D6): a prefilled maximum invites silent over-request and
// hides the operator's own choice.
const quantity = ref(null);
const loading = ref(false);

// Destination barcode preview only (kept from the staging dialog). Rendered
// from GEN_REF_BCGENCODE; it is never the source document.
const nextBarcode = ref("");
const loadingBarcode = ref(false);

const maxQty = computed(() => Number(props.max_qty) || 0);

const quantityError = computed(() => {
  if (quantity.value === null || quantity.value === "") return "";
  const qty = Number(quantity.value);
  if (!Number.isFinite(qty) || qty <= 0) return "Quantity harus lebih dari 0";
  if (qty > maxQty.value) return `Quantity maksimal ${maxQty.value}`;
  return "";
});

const quantityValid = computed(() => {
  const qty = Number(quantity.value);
  return (
    quantity.value !== null &&
    quantity.value !== "" &&
    Number.isFinite(qty) &&
    qty > 0 &&
    qty <= maxQty.value
  );
});

const stateSubmit = computed(() => !quantityValid.value || loading.value);

onMounted(async () => {
  await getNextBarcode();
});

const getNextBarcode = async () => {
  loadingBarcode.value = true;
  try {
    const response = await api_web.get("receive/checkLastBarcode/0");
    nextBarcode.value = response.data.lastBarcode;
  } catch {
    nextBarcode.value = "";
  } finally {
    loadingBarcode.value = false;
  }
};

// Hard bound at the input, not only in the message: a value above `max_qty`
// is clamped so the operator cannot submit an out-of-range request by luck.
const onQuantityChange = (val) => {
  if (val === "" || val === null) return;
  const qty = Number(val);
  if (Number.isFinite(qty) && qty > maxQty.value) {
    quantity.value = maxQty.value;
  }
};

const onSubmitData = () => {
  if (!quantityValid.value) return;

  $q.dialog({
    title: "Confirmation",
    message: `Buat barcode untuk ${props.item_code} dari ${props.source_form} ${props.source_docno} sebanyak ${quantity.value} ?`,
    cancel: true,
    persistent: true,
  }).onOk(() => {
    saveBarcode();
  });
};

const saveBarcode = async () => {
  loading.value = true;
  try {
    const response = await api_web.post("receive/saveDirectBarcode", {
      source_docno: props.source_docno,
      source_form: props.source_form,
      item_code: props.item_code,
      quantity: Number(quantity.value),
    });
    onDialogOK({ barcode: response.data.TRCVBC_BCCD });
  } catch (e) {
    // 406 means the locked pool changed under us (someone labelled it first).
    // There is no reservation to release and no safe auto-retry: surface it,
    // close this dialog, and let the caller reopen the picker.
    const status = e?.response?.status ?? e?.status;
    if (status === 406) {
      $q.notify({
        type: "negative",
        message: `Stok sumber ${props.source_form} ${props.source_docno} untuk ${props.item_code} sudah berubah. Silakan pilih sumber stok lagi.`,
        timeout: 0,
        actions: [{ label: "Tutup", color: "white", handler: () => {} }],
      });
      onDialogOK({ stale: true });
      return;
    }
    $q.notify({
      type: "negative",
      message: "Gagal membuat barcode. Silakan coba lagi.",
      timeout: 0,
      actions: [{ label: "Tutup", color: "white", handler: () => {} }],
    });
  } finally {
    loading.value = false;
  }
};
</script>
