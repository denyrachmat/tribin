<template>
  <q-page class="q-pa-md">
    <div class="row">
      <div class="col">
        <div class="text-h4">Print Form Return</div>
      </div>
    </div>

    <div class="row q-pt-md q-gutter-md">
      <div class="col-12 col-md-6">
        <q-select
          outlined
          dense
          v-model="doc"
          :options="options"
          label="No. DO Return"
          placeholder="Ketik nomor DO atau nama supplier"
          use-input
          input-debounce="300"
          emit-value
          map-options
          option-value="value"
          option-label="label"
          :loading="loadingOpts"
          @filter="onFilter"
        >
          <template v-slot:option="scope">
            <q-item v-bind="scope.itemProps">
              <q-item-section>
                <q-item-label>{{ scope.opt.label }}</q-item-label>
                <q-item-label caption>
                  {{ scope.opt.date }} &middot; {{ scope.opt.supplier || "-" }}
                </q-item-label>
              </q-item-section>
            </q-item>
          </template>
          <template v-slot:no-option>
            <q-item>
              <q-item-section class="text-grey">No results</q-item-section>
            </q-item>
          </template>
        </q-select>
      </div>
    </div>

    <div class="row q-pt-md">
      <div class="col">
        <q-btn
          color="cyan"
          icon="picture_as_pdf"
          label="Print"
          :loading="loading"
          :disable="!doc"
          @click="onPrint"
        />
      </div>
    </div>
  </q-page>
</template>

<script setup>
import { ref } from "vue";
import { useQuasar } from "quasar";
import { api_web } from "boot/axios";

const $q = useQuasar();
const doc = ref(null);
const options = ref([]);
const loadingOpts = ref(false);
const loading = ref(false);

const loadOptions = async (val) => {
  loadingOpts.value = true;
  try {
    const response = await api_web.get("report-form/form-return-options", {
      params: { q: val || "" },
    });
    options.value = response.data?.data || [];
  } catch (e) {
    options.value = [];
  } finally {
    loadingOpts.value = false;
  }
};

const onFilter = (val, update) => {
  update(() => {
    loadOptions(val);
  });
};

const onPrint = async () => {
  const val = String(doc.value || "").trim();
  if (!val) return;
  loading.value = true;
  api_web
    .get(`report/formReturn/${encodeURIComponent(val)}`, {
      responseType: "blob",
    })
    .then((response) => {
      const url = URL.createObjectURL(
        new Blob([response.data], { type: "application/pdf" })
      );
      window.open(url, "_blank");
    })
    .catch((e) => {
      $q.notify({
        type: "negative",
        message: `Print gagal: ${
          e?.response?.data?.message || e?.message || e
        }`,
        timeout: 8000,
      });
    })
    .finally(() => {
      loading.value = false;
    });
};
</script>
