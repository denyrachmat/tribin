<template>
  <q-dialog
    ref="dialogRef"
    @hide="onDialogHide"
    transition-show="slide-up"
    transition-hide="slide-down"
  >
    <q-card class="q-dialog-plugin bg-white" style="width: 780px; max-width: 95vw">
      <q-card-section class="q-pb-xs">
        <div class="text-h6">Choose Period</div>
        <div class="text-caption text-grey-8">
          This document has more than one rental period. Which one do you want?
        </div>
      </q-card-section>

      <q-separator />

      <q-list separator>
        <q-item
          v-for="(p, i) in periods"
          :key="i"
          clickable
          :active="picked === i"
          active-class="bg-blue-1"
          @click="picked = i"
        >
          <q-item-section avatar>
            <q-radio v-model="picked" :val="i" />
          </q-item-section>

          <q-item-section>
            <div class="row q-col-gutter-sm text-caption text-grey-7">
              <div class="col-3">Sales Order</div>
              <div class="col-3">Period</div>
              <div class="col-3">Invoice No</div>
              <div class="col-3">Transaction Date</div>
            </div>
            <div class="row q-col-gutter-sm text-body2">
              <div class="col-3 ellipsis" :title="p.slocd">
                {{ p.slocd || "-" }}
              </div>
              <div class="col-3">{{ fmt(p.period_fr, p.period_to) }}</div>
              <div class="col-3 ellipsis" :title="p.invcd">
                {{ p.invcd || "-" }}
              </div>
              <div class="col-3">
                {{ dt(p.issue_dt) }}
                <q-badge
                  v-if="p.n_dlvcd > 1"
                  color="teal"
                  class="q-ml-sm"
                  :label="`${p.n_dlvcd} SJ`"
                />
              </div>
            </div>
            <div class="text-caption text-grey-7 q-mt-xs">
              DO: {{ p.dlvcd }}
            </div>
          </q-item-section>
        </q-item>
      </q-list>

      <q-card-actions align="right">
        <q-btn flat label="Cancel" color="grey-8" v-close-popup />
        <q-btn
          unelevated
          label="Print"
          color="primary"
          :disable="picked === null"
          @click="onPick(picked)"
        />
      </q-card-actions>
    </q-card>
  </q-dialog>
</template>

<script setup>
import { ref } from "vue";
import { useDialogPluginComponent } from "quasar";

const props = defineProps({
  periods: { type: Array, default: () => [] },
});

defineEmits([...useDialogPluginComponent.emits]);

const { dialogRef, onDialogHide, onDialogOK } = useDialogPluginComponent();

const picked = ref(props.periods.length ? 0 : null);

const onPick = (i) => {
  if (i === null || i === undefined) return;
  picked.value = i;
  onDialogOK(i);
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

const fmt = (fr, to) => (fr ? `${dt(fr)} - ${dt(to)}` : "-");
</script>
