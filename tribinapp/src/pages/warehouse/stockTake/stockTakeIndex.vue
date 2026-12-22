<template>
  <div class="q-pa-md">
    <div class="row q-pb-md">
      <div class="col">
        <span class="text-h4">Stock Taking</span>
      </div>
      <div class="col text-right">
        <!-- <q-btn icon="add" color="blue" @click="onClickNew([])">
          <q-tooltip>Create New Delivery</q-tooltip>
        </q-btn> -->
      </div>
    </div>

    <q-separator />
    <div class="row q-col-gutter-md q-pt-md">
      <div class="col-10">
        <q-input filled v-model="date" label="Eff Date" dense>
          <template v-slot:prepend>
            <q-icon name="event" class="cursor-pointer">
              <q-popup-proxy
                cover
                transition-show="scale"
                transition-hide="scale"
              >
                <q-date v-model="date" mask="YYYY-MM-DD">
                  <div class="row items-center justify-end">
                    <q-btn v-close-popup label="Close" color="primary" flat />
                  </div>
                </q-date>
              </q-popup-proxy>
            </q-icon>
          </template>
        </q-input>
      </div>
      <div class="col-2 text-right">
        <q-checkbox
          name="registerItem"
          v-model="isRegisterItem"
          label="Register New Item ?"
        />
      </div>
    </div>
    <div class="row q-col-gutter-md q-pt-md">
      <div class="col-11">
        <q-uploader
          ref="uploaderRef"
          class="full-height"
          label="Upload Stock Take"
          color="amber"
          text-color="black"
          accept=".xlsx,.xls"
          :max-files="date ? 1 : 0"
          style="width: 100%"
          :auto-upload="false"
          :hide-upload-btn="false"
          :url="''"
          @added="onAdded"
        />
      </div>
      <div class="col-1 flex flex-center">
        <q-btn
          icon="download"
          color="primary"
          label="Template"
          no-caps
          :loading="downloadingTemplate"
          @click="downloadTemplate"
        >
          <q-tooltip>Download stock take template (.xlsx)</q-tooltip>
        </q-btn>
      </div>
    </div>

    <div class="row q-col-gutter-md q-pt-md"></div>
  </div>
</template>
<script setup>
import { ref, onMounted, computed } from "vue";
import { useQuasar, useDialogPluginComponent } from "quasar";
import { api, api_web } from "boot/axios";

const $q = useQuasar();
const date = ref("");
const selected_file = ref(null);
const check_if_document_upload = ref(false);
const isRegisterItem = ref(false);
const uploaderRef = ref(null)
const downloadingTemplate = ref(false)

const downloadTemplate = async () => {
  if (downloadingTemplate.value) return
  downloadingTemplate.value = true
  try {
    const resp = await api_web.get("inventory/downloadStockTakeTemplate", {
      responseType: "blob",
    })
    const url = window.URL.createObjectURL(new Blob([resp.data]))
    const a = document.createElement("a")
    a.href = url
    a.setAttribute("download", "stock_take_template.xlsx")
    document.body.appendChild(a)
    a.click()
    a.remove()
    window.URL.revokeObjectURL(url)
  } catch (err) {
    console.log("download template failed", err)
    $q.notify({ type: "negative", message: "Gagal download template" })
  } finally {
    downloadingTemplate.value = false
  }
}

const file_selected = (file) => {
  selected_file.value = file[0];
  check_if_document_upload.value = true;
};

const factoryFn = (val) => {
  return new Promise((resolve, reject) => {
    let fd = new FormData();
    fd.append("file", selected_file.value);
    fd.append("date", date.value);
    fd.append("isRegItem", isRegisterItem.value);

    api_web
      .post("inventory/uploadStockTake", fd)
      .then((resp) => {
        console.log("request success", resp);
        resolve(resp);
      })
      .catch((err) => {
        console.log("request failed", err);
        reject(err);
      });
  });
};

const onAdded = async (files) => {
  // max 1 file juga bisa kamu enforce di sini
  const file = files?.[0];
  if (!file) return;

  // optional: kalau ada file lain di queue, hapus
  // uploaderRef.value?.removeQueuedFiles?.()

  try {
    // tandai uploading (kalau method ini ada di versi Quasar kamu)
    uploaderRef.value?.updateFileStatus?.(file, "uploading");

    const fd = new FormData();
    fd.append("file", file); // <-- pakai file dari QUploader, bukan selected_file.value
    fd.append("date", date.value);
    fd.append("isRegItem", isRegisterItem.value);

    const resp = await api_web.post("inventory/uploadStockTake", fd, {
      headers: { "Content-Type": "multipart/form-data" },
      onUploadProgress: (e) => {
        if (!e.total) return;
        const pct = Math.round((e.loaded * 100) / e.total);

        // update progress QUploader (method bisa beda tergantung versi)
        // coba salah satu yang tersedia:
        // uploaderRef.value?.updateFileProgress?.(file, pct);
        // atau:
        uploaderRef.value?.updateFileStatus?.(file, 'uploading', e.loaded)
      },
    });

    console.log("request success", resp);

    // tandai selesai
    uploaderRef.value?.updateFileStatus?.(file, "uploaded");

    $q.notify({ type: "positive", message: "Upload sukses" });

    // optional: bersihin list biar nggak numpuk
    // uploaderRef.value?.removeFile?.(file)
  } catch (err) {
    console.log("request failed", err);

    uploaderRef.value?.updateFileStatus?.(file, "failed");

    $q.notify({ type: "negative", message: "Upload gagal" });
  }
};

const failedUpload = (err, files) => {
  console.log(err);
};
</script>
