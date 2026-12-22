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
        <div class="text-h6">Create Item Master</div>
      </q-card-section>

      <q-card-section class="q-pa-sm">
        <div class="row">
          <div class="col">
            <q-input
              label="Item Code"
              dense
              v-model="itemData.MITM_ITMCD"
              filled
              :readonly="props.isAutoCD || !!props.dataForUpdate"
              v-if="checkIsNeeded('MITM_ITMCD')"
            />
          </div>
          <div class="col q-pl-md">
            <q-input
              label="Item Name"
              dense
              v-model="itemData.MITM_ITMNM"
              filled
              v-if="checkIsNeeded('MITM_ITMNM')"
            />
          </div>
        </div>
        <div class="row q-pt-md">
          <div class="col">
            <q-select
              dense
              filled
              label="UOM"
              v-model="itemData.MITM_STKUOM"
              :options="listUOM"
              behavior="dialog"
              option-label="MUOM_UOMNM"
              option-value="MUOM_UOMCD"
              emit-value
              map-options
              :loading="loading"
              v-if="checkIsNeeded('MITM_STKUOM')"
            />
          </div>
          <div class="col q-pl-md">
            <q-input
              label="Item Brand"
              dense
              v-model="itemData.MITM_BRAND"
              filled
              v-if="checkIsNeeded('MITM_BRAND')"
            />
          </div>
        </div>
        <div class="row q-pt-md">
          <div class="col">
            <q-input
              label="Item Model"
              dense
              v-model="itemData.MITM_MODEL"
              filled
              v-if="checkIsNeeded('MITM_MODEL')"
            />
          </div>
          <div class="col q-pl-md">
            <q-input
              label="Item Specification"
              dense
              v-model="itemData.MITM_SPEC"
              filled
              v-if="checkIsNeeded('MITM_SPEC')"
            />
          </div>
        </div>
        <div class="row q-pt-md">
          <div class="col">
            <q-select
              dense
              filled
              label="COA"
              v-model="itemData.MITM_COACD"
              :options="listCOA"
              use-input
              behavior="dialog"
              option-label="MCOA_COANM"
              option-value="MCOA_COACD"
              @filter="(val, update, abort) => filterFn(val, update, abort)"
              emit-value
              map-options
              :loading="loading"
              v-if="checkIsNeeded('MITM_COACD')"
            />
          </div>
          <div class="col q-pl-md">
            <q-input
              label="Category"
              dense
              v-model="itemData.MITM_ITMCAT"
              filled
              v-if="checkIsNeeded('MITM_ITMCAT') && isNewCat"
            >
              <template v-slot:append>
                <q-btn
                  round
                  dense
                  flat
                  :icon="isNewCat ? 'list' : 'add'"
                  @click="isNewCat = !isNewCat"
                >
                  <q-tooltip>{{
                    isNewCat
                      ? "Choose existing category"
                      : "Insert new category"
                  }}</q-tooltip>
                </q-btn>
              </template>
            </q-input>
            <q-select
              dense
              filled
              label="Category"
              v-model="itemData.MITM_ITMCAT"
              :options="listCat"
              :loading="loading"
              v-else-if="checkIsNeeded('MITM_ITMCAT') && !isNewCat"
            >
              <template v-slot:append>
                <q-btn
                  round
                  dense
                  flat
                  :icon="isNewCat ? 'list' : 'add'"
                  @click="isNewCat = !isNewCat"
                >
                  <q-tooltip>{{
                    isNewCat
                      ? "Choose existing category"
                      : "Insert new category"
                  }}</q-tooltip>
                </q-btn>
              </template>
            </q-select>
          </div>
        </div>

        <div class="row q-pt-md">
          <div class="col">
            <q-option-group
              v-model="itemData.MITM_ITMTYPE"
              :options="[
                {
                  label: 'Finished Good',
                  value: '1',
                },
                {
                  label: 'Spare Parts',
                  value: '2',
                },
                {
                  label: 'Service',
                  value: '3',
                },
              ]"
              color="primary"
              inline
            />
          </div>
        </div>
      </q-card-section>

      <q-card-actions align="right">
        <q-btn label="OK" color="primary" @click="onSubmitData()" />
        <q-btn flat label="Cancel" color="red" @click="onDialogCancel" />
      </q-card-actions>
    </q-card>
  </q-dialog>
</template>
<script setup>
import { api, api_web } from "boot/axios";
import { ref, onMounted } from "vue";
import { useQuasar, useDialogPluginComponent } from "quasar";

const { dialogRef, onDialogHide, onDialogOK, onDialogCancel } =
  useDialogPluginComponent();

const $q = useQuasar();
const itemData = ref({
  MITM_ITMCD: "",
  MITM_ITMNM: "",
  MITM_STKUOM: "",
  MITM_ITMTYPE: 1,
  MITM_BRAND: "",
  MITM_MODEL: "",
  MITM_SPEC: "",
  MITM_ITMCAT: "",
  MITM_COACD: "",
  MITM_ITMCAT: "",
});
const loading = ref(false);
const isNewCat = ref(false);
const listUOM = ref([]);
const listCOA = ref([]);
const listCat = ref([]);

const props = defineProps({
  ItemCat: String,
  ItemType: String,
  isAutoCD: Boolean,
  listOpenField: Array,
  dataForUpdate: Object,
});

onMounted(() => {
  getDataIndex();
  getCategory();
  itemData.value.MITM_ITMCAT = props.ItemCat;
  itemData.value.MITM_ITMTYPE = props.ItemType;

  if (props.dataForUpdate) {
    itemData.value = props.dataForUpdate;

    const regex = /\(([^)]+)\)/;
    const match = props.dataForUpdate.MITM_ITMNMREAL.match(regex);

    if (match) {
      itemData.value.MITM_ITMNM = match[1];
    } else {
      itemData.value.MITM_ITMNM = props.dataForUpdate.MITM_ITMNMREAL;
    }
  }
});

const filterFn = (val, update, abort, fun) => {
  update(async () => {
    await api_web
      .post("item/getListCoasAPI", {
        search: val,
      })
      .then((datas) => {
        listCOA.value = datas.data;
      });
  });
};

const onSubmitData = () => {
  $q.dialog({
    title: "Confirmation",
    message: `Do you want to save this item ?`,
    cancel: true,
    persistent: true,
  }).onOk(async () => {
    // Editing an existing item must hit update(), not simpan() — simpan() now
    // rejects an existing code with 406 "sudah terdaftar".
    const request = props.dataForUpdate
      ? api_web.put(`item/${btoa(itemData.value.MITM_ITMCD)}`, itemData.value)
      : api_web.post("item", itemData.value);

    await request.then((val) => {
      onDialogOK(val.data.data);
    });
  });
};

const getDataIndex = async () => {
  loading.value = true;
  await api_web
    .get("item/formAPI")
    .then((response) => {
      loading.value = false;
      listUOM.value = response.data.uoms;
      listCOA.value = response.data.coas;
    })
    .catch(() => {
      loading.value = false;
    });
};

const getCategory = async () => {
  loading.value = true;
  await api_web
    .get("item/getCategory")
    .then((response) => {
      loading.value = false;
      listCat.value = response.data;
    })
    .catch(() => {
      loading.value = false;
    });
};

const checkIsNeeded = (field) => {
  return (
    props.listOpenField.length === 0 || props.listOpenField.includes(field)
  );
};
</script>
