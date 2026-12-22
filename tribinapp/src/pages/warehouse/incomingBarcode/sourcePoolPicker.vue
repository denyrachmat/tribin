<template>
  <q-dialog
    ref="dialogRef"
    @hide="onDialogHide"
    transition-show="slide-up"
    transition-hide="slide-down"
    full-width
    persistent
  >
    <q-card class="q-dialog-plugin bg-white q-pa-sm" style="width: 1000px; max-width: 90vw">
      <q-card-section>
        <div class="text-h6">Pilih Sumber Stok</div>
        <div class="text-caption text-grey-8">
          Pilih satu dokumen sumber yang akan diberi barcode. Stok yang sudah
          berbarcode tidak muncul di sini.
        </div>
      </q-card-section>

      <q-card-section class="q-pa-sm">
        <q-input
          dense
          outlined
          v-model="filter"
          placeholder="Cari dokumen / item"
          debounce="500"
          @update:model-value="onSearch()"
        >
          <template v-slot:append>
            <q-icon name="search" />
          </template>
        </q-input>

        <q-table
          dense
          flat
          :rows="rows"
          :columns="cols"
          row-key="poolKey"
          :loading="loading"
          :pagination="pagination"
          :rows-per-page-options="[0]"
          binary-state-sort
          @request="onRequest"
          @row-click="(evt, row) => onDialogOK(row)"
          class="q-pt-sm"
          style="cursor: pointer"
        >
          <template v-slot:no-data>
            <div class="q-pa-md text-grey-8">Tidak ada sumber stok yang tersedia.</div>
          </template>
        </q-table>
      </q-card-section>

      <q-card-actions align="right">
        <q-btn flat label="Cancel" color="red" @click="onDialogCancel" />
      </q-card-actions>
    </q-card>
  </q-dialog>
</template>

<script setup>
import { ref, onMounted } from "vue";
import { api_web } from "boot/axios";
import { useQuasar, useDialogPluginComponent } from "quasar";

const { dialogRef, onDialogHide, onDialogOK, onDialogCancel } =
  useDialogPluginComponent();

const $q = useQuasar();

const rows = ref([]);
const loading = ref(false);
const filter = ref("");
const pagination = ref({ page: 1, rowsPerPage: 100, rowsNumber: 0 });

const cols = [
  { name: "item_code", label: "Item Code", field: "item_code", align: "left", sortable: true },
  { name: "item_name", label: "Item Name", field: "item_name", align: "left" },
  { name: "source_docno", label: "Dokumen Sumber", field: "source_docno", align: "left", sortable: true },
  { name: "source_form", label: "Form", field: "source_form", align: "left" },
  { name: "entry_date", label: "Tanggal Masuk", field: "entry_date", align: "left", sortable: true },
  { name: "available_qty", label: "Tersedia", field: "available_qty", align: "right", sortable: true },
];

// A pool's identity is the full ownership key, so two documents with the same
// item never collide in the table's row-key.
const keyOf = (row) =>
  [row.source_docno, row.source_form, row.item_code, row.location, row.branch].join("|");

const getData = async () => {
  loading.value = true;
  try {
    const response = await api_web.get("receive/unbarcodedSourcePools", {
      params: {
        q: filter.value,
        page: pagination.value.page,
        per_page: pagination.value.rowsPerPage,
      },
    });
    const data = response.data;
    rows.value = (data.data || []).map((row) => ({ ...row, poolKey: keyOf(row) }));
    pagination.value.rowsNumber = data.total || 0;
  } catch (e) {
    rows.value = [];
    pagination.value.rowsNumber = 0;
  } finally {
    loading.value = false;
  }
};

const onRequest = (props) => {
  pagination.value.page = props.pagination.page;
  pagination.value.rowsPerPage = props.pagination.rowsPerPage || 100;
  getData();
};

// The pool list is a point-in-time hint: the backend re-checks under lock on
// submit. Re-fetch on search and on every open, never cache it as authority.
const onSearch = () => {
  pagination.value.page = 1;
  getData();
};

onMounted(() => {
  getData();
});
</script>
