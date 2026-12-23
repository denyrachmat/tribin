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

        <!-- Destination preview. Two operator choices: generate a NEW barcode
             (server allocates, shown as a preview from checkLastBarcode) or
             reuse an EXISTING barcode of this same item. The reused string is
             re-checked server-side under lock; the stock shown here is only a
             hint. Never sent as source_docno. -->
        <q-card flat bordered class="q-pa-sm q-mb-md bg-grey-2">
          <q-option-group
            v-model="mode"
            :options="modeOptions"
            inline
            color="primary"
            class="q-mb-sm"
          />

          <template v-if="mode === 'new'">
            <div class="text-caption text-grey-8">Barcode Baru (tujuan)</div>
            <div class="text-body2 text-weight-medium">
              <span v-if="nextBarcode">{{ nextBarcode }}</span>
              <span v-else class="text-grey-6">
                {{ loadingBarcode ? "Memuat…" : "—" }}
              </span>
            </div>
          </template>

          <template v-else>
            <div class="text-caption text-grey-8">Barcode Lama (tujuan)</div>
            <q-select
              v-model="chosenBarcode"
              :options="reusableOptions"
              :loading="loadingReusable"
              :error="reuseError !== ''"
              :error-message="reuseError"
              emit-value
              map-options
              dense
              outlined
              label="Pilih barcode lama"
              :hint="reusableHint"
              class="q-mt-xs"
              @update:model-value="reuseError = ''"
            />
          </template>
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

// 'new' = current behaviour (server allocates a new barcode); 'existing' = reuse
// a barcode of this same item that still carries stock.
const mode = ref("new");
const modeOptions = [
  { label: "Barcode Baru", value: "new" },
  { label: "Barcode Lama (item sama)", value: "existing" },
];
const reusable = ref([]);
const loadingReusable = ref(false);
const chosenBarcode = ref(null);
const reuseError = ref("");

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

const stateSubmit = computed(() => {
  if (loading.value) return true;
  if (mode.value === "existing") {
    return !chosenBarcode.value || !quantityValid.value;
  }
  return !quantityValid.value;
});

const reusableOptions = computed(() =>
  reusable.value.map((r) => ({
    label:
      Number(r.qty) > 0
        ? `${r.barcode} — stok ${r.qty} @ ${r.loc}`
        : `${r.barcode} — stok 0 @ ${r.loc} (tidak bisa dipakai)`,
    value: r.barcode,
  }))
);

const reusableHint = computed(() => {
  if (loadingReusable.value) return "Memuat barcode lama…";
  if (reusable.value.length === 0) {
    return "Item ini belum punya barcode lama";
  }
  return "Barcode lama item ini (stok 0 tidak bisa dipakai)";
});

onMounted(async () => {
  await getNextBarcode();
  await getReusableBarcodes();
});

const getReusableBarcodes = async () => {
  loadingReusable.value = true;
  try {
    const response = await api_web.get(
      `receive/reusableBarcodes?item_code=${encodeURIComponent(props.item_code)}`
    );
    reusable.value = Array.isArray(response.data?.data) ? response.data.data : [];
  } catch {
    reusable.value = [];
  } finally {
    loadingReusable.value = false;
  }
};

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
  if (stateSubmit.value) return;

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
    const payload = {
      source_docno: props.source_docno,
      source_form: props.source_form,
      item_code: props.item_code,
      quantity: Number(quantity.value),
    };
    // Sent ONLY when reusing: an empty/absent value keeps the server's
    // generate-new path untouched.
    if (mode.value === "existing") {
      payload.barcode = chosenBarcode.value;
    }
    const response = await api_web.post("receive/saveDirectBarcode", payload);
    onDialogOK({ barcode: response.data.TRCVBC_BCCD });
  } catch (e) {
    // 406 covers a stale locked pool and a rejected reuse label. Neither has a
    // reservation to release nor a safe auto-retry: surface it, close the
    // dialog, and let the caller reopen the picker.
    const status = e?.response?.status ?? e?.status;
    if (status === 406) {
      // The server answers reuse rejections under a `barcode` key; a stale
      // pool answers under `item_code`. Only the former is about the label.
      const rejectedLabel = e?.response?.data && "barcode" in e.response.data;
      if (mode.value === "existing" && rejectedLabel) {
        // Keep the dialog's own pick list honest: the chosen label no longer
        // qualifies for this item.
        await getReusableBarcodes();
        reuseError.value = "Barcode lama tidak valid lagi untuk item ini";
        return;
      }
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
