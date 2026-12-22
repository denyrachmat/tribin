<template>
  <div class="q-pa-md">
    <div class="row">
      <div class="col">
        <div class="text-h6">Assign Condition Group</div>
      </div>
    </div>

    <div class="row q-pt-md">
      <div class="col">
        <div class="row">
          <div class="col">
            <q-input
              label="Group Name"
              outlined
              dense
              v-model="groupName"
              :disable="mode === 'edit'"
            >
              <template v-slot:after>
                <q-btn
                  dense
                  icon="search"
                  color="blue"
                  flat
                  @click="onOpenCondition"
                />
              </template>
            </q-input>
          </div>
          <div class="col text-right">
            <q-btn-group outline>
              <q-btn outline color="blue" icon="description" @click="newData">
                <q-tooltip>New</q-tooltip>
              </q-btn>
              <q-btn
                outline
                color="blue"
                icon="save"
                @click="onOKClick"
                :disable="!groupName || selected.length === 0"
              >
                <q-tooltip>Save Conditions</q-tooltip>
              </q-btn>
              <q-btn outline color="blue" icon="add" @click="onAddCondition()">
                <q-tooltip>Add more conditions</q-tooltip>
              </q-btn>
              <q-btn
                v-if="isRoot"
                outline
                color="orange"
                icon="send"
                @click="transferAllDataToCG()"
              >
                <q-tooltip>Transfer Data from This CG to Another CG</q-tooltip>
              </q-btn>
              <q-btn
                outline
                color="red"
                icon="delete"
                @click="deleteData"
                :disable="!groupName"
              >
                <q-tooltip>Delete</q-tooltip>
              </q-btn>
            </q-btn-group>
          </div>
        </div>

        <div class="row q-pt-md">
          <div class="col">
            <q-btn-toggle
              v-model="condType"
              spread
              class="my-custom-toggle"
              no-caps
              rounded
              unelevated
              toggle-color="primary"
              color="white"
              text-color="primary"
              :options="[
                { label: 'Quotation', value: 'quo' },
                { label: 'Invoice', value: 'inv' },
              ]"
            />
          </div>
        </div>
        <div class="row q-pt-md">
          <div class="col" style="max-height: 80vh; overflow: auto">
            <q-list bordered>
              <q-item
                class="q-my-sm"
                clickable
                v-ripple
                tag="label"
                v-if="rows.length === 0"
              >
                <q-item-section v-if="loading">
                  Data is loading, please wait.
                </q-item-section>
                <q-item-section v-else> No Data Available ! </q-item-section>
              </q-item>
              <q-item
                v-for="(cond, idx) in rows"
                :key="idx"
                class="q-my-sm"
                clickable
                v-ripple
                tag="label"
                v-else
              >
                <!-- <q-item-section avatar>
                  <q-avatar color="primary" text-color="white">
                    {{ contact.letter }}
                  </q-avatar>
                </q-item-section> -->
                <q-item-section side top>
                  <q-checkbox v-model="selected" :val="cond.id" />
                </q-item-section>

                <q-item-section>
                  <q-item-label>{{ cond.MCONDITION_DESCRIPTION }}</q-item-label>
                  <q-item-label caption lines="1">Description</q-item-label>
                </q-item-section>

                <q-item-section side>
                  <q-btn
                    icon="delete"
                    color="red"
                    outline
                    @click="onDeleteCondition(cond.id)"
                  />
                </q-item-section>
              </q-item>
            </q-list>
          </div>
        </div>
      </div>
    </div>
  </div>
</template>
<script setup>
import { ref, onMounted, computed } from "vue";
import { useQuasar, useDialogPluginComponent, QSpinnerFacebook } from "quasar";
import { api, api_web } from "boot/axios";

import assignConditionsView from "./assignConditionsView.vue";
import positionAssignCondition from "./positionAssignCondition.vue";
import exportDataView from "../exportData/exportDataView.vue";

const columns = ref([
  {
    name: "id",
    align: "left",
    label: "ID",
    field: "id",
    sortable: true,
  },
  {
    name: "MCONDITION_DESCRIPTION",
    align: "left",
    label: "Description",
    field: "MCONDITION_DESCRIPTION",
    sortable: true,
  },
]);
const rows = ref([]);
const initialPagination = ref({
  sortBy: "desc",
  descending: false,
  rowsPerPage: 0,
  // rowsNumber: xx if getting data from a server
});
const selected = ref([]);
const groupName = ref("");
const mode = ref("new");
const loading = ref(false);
const condType = ref('quo')
const $q = useQuasar();

/**
 * Cosmetic only: the server-side role guard in CompanyGroupController::
 * transferData() is the real control, this just hides the button.
 */
const loggedUser = (() => {
  const raw =
    document.cookie
      .split("; ")
      .find((row) => row.startsWith("user_det="))
      ?.split("=")[1] || "";
  try {
    return raw ? JSON.parse(decodeURIComponent(raw)) : {};
  } catch (e) {
    return {};
  }
})();
const isRoot = computed(() => loggedUser.role === "root");

const { dialogRef, onDialogHide, onDialogOK, onDialogCancel } =
  useDialogPluginComponent();

onMounted(() => {
  getData();
});

const newData = () => {
  selected.value = [];
  groupName.value = "";
  mode.value = "new";
};

const deleteData = () => {
  $q.dialog({
    title: "Confirmation",
    message: `Are you sure want to delete this group ?`,
    cancel: true,
    persistent: true,
  }).onOk(async () => {
    $q.loading.show({
      spinner: QSpinnerFacebook,
      spinnerColor: "yellow",
      spinnerSize: 140,
      backgroundColor: "purple",
      message: "Save your information, Hang on...",
      messageColor: "black",
    });
    await api
      .delete(`/master/conditions/deleteDataGroup/${btoa(groupName.value)}`)
      .then((response) => {
        $q.loading.hide();
        newData();
      });
  });
};

const getData = async () => {
  loading.value = true;
  await api
    .get("/master/conditions/getdata")
    .then((response) => {
      console.log(response);
      loading.value = false;
      rows.value = response.data;
    })
    .catch((e) => {
      loading.value = false;
    });
};

const onOpenCondition = () => {
  $q.dialog({
    component: assignConditionsView,
    // persistent: true,
  }).onOk(async (val) => {
    if (val.MCONDITION_RPT_STAT.includes('INVOICE_COND - ')) {
      condType.value = 'inv'
    } else {
      condType.value = 'quo'
    }

    const groupNameTemp = val.MCONDITION_RPT_STAT.replaceAll(`INVOICE_COND - `, '');
    groupName.value = groupNameTemp

    selected.value = val.group.map((valmap) => valmap.id);
    mode.value = "edit";
  });
};

const onOKClick = () => {
  $q.dialog({
    component: positionAssignCondition,
    componentProps: {
      groups: groupName.value,
      typeGroup: condType.value,
      listCond: rows.value.filter((fil) => selected.value.includes(fil.id)),
    },
    // persistent: true,
  }).onOk(async (val) => {
    newData();
  });
};

const onAddCondition = () => {
  $q.dialog({
    title: "Add Conditions",
    message: "Input conditions",
    prompt: {
      model: "",
      isValid: (val) => val.length > 2, // << here is the magic
      type: "text", // optional
    },
    cancel: true,
    persistent: true,
  }).onOk(async (datas) => {
    // console.log('>>>> OK, received', data)
    await api_web
      .post("condition", {
        MCONDITION_DESCRIPTION: datas,
        MCONDITION_ORDER_NUMBER: null,
      })
      .then(async (response) => {
        newData();
        await getData();
      });
  });
};

const onDeleteCondition = (id) => {
  $q.dialog({
    title: "Confirmation",
    message: `Are you sure want to delete this data ?`,
    cancel: true,
    persistent: true,
  }).onOk(async () => {
    await api_web.delete(`condition/${btoa(id)}`).then(async (response) => {
      newData();
      await getData();
    });
  });
};

const saveData = () => {
  $q.dialog({
    title: "Confirmation",
    message: `Do you want to save this data ?`,
    cancel: true,
    persistent: true,
  }).onOk(async () => {
    if (id.value) {
      await api_web
        .put(`condition/${btoa(id.value)}`, {
          MCONDITION_DESCRIPTION: MCONDITION_DESCRIPTION.value,
          MCONDITION_ORDER_NUMBER: null,
        })
        .then((response) => {
          newData();
        });
    } else {
      await api_web
        .post("condition", {
          MCONDITION_DESCRIPTION: MCONDITION_DESCRIPTION.value,
          MCONDITION_ORDER_NUMBER: null,
        })
        .then((response) => {
          newData();
        });
    }
  });
};

const transferAllDataToCG = () => {
  if (!isRoot.value) return;

  $q.dialog({
    component: exportDataView,
    componentProps: {
      table: ["M_COND_GROUP", "M_CONDITIONS"],
    },
    // persistent: true,
  }).onOk(async (val) => {});
};
</script>
<style lang="sass">
.my-sticky-header-table
  /* height or max-height is important */
  height: 50vh

  .q-table__top,
  .q-table__bottom,
  thead tr:first-child th
    /* bg color is important for th; just specify one */
    background-color: #fff

  thead tr th
    position: sticky
    z-index: 1
  thead tr:first-child th
    top: 0

  /* this is when the loading indicator appears */
  &.q-table--loading thead tr:last-child th
    /* height of all previous header rows */
    top: 48px

  /* prevent scrolling behind sticky top row on focus */
  tbody
    /* height of all previous header rows */
    scroll-margin-top: 48px
</style>
