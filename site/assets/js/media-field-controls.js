/** Native controls shared by the Image, File and Media File field forms. */
window.FlexiMediaField = (() => {
  const placeholder = 'data:image/gif;base64,R0lGODlhAQABAAD/ACwAAAAAAQABAAACADs=';
  const row = element => FlexiForm.element(element)?.closest('.fcfieldval_container');
  const counter = key => document.getElementById('custom_' + key);

  function changeCount(key, delta) {
    const input = counter(key);
    if (!input) return;
    if (delta) input.value = Math.max(0, (parseInt(input.value, 10) || 0) + delta) || '';
    input.dispatchEvent(new FocusEvent('blur'));
  }

  function resetRemoval(input) {
    if (!input) return;
    input.checked = false;
    FlexiForm.change(input);
  }

  function beforeToggle(button, kind) {
    const box = row(button);
    const preview = box.querySelector('.fcfield_preview_box');
    const media = box.querySelector('.fc_media_file_box');
    if (media && kind !== 'image') {
      FlexiForm.show(preview, !FlexiForm.visible(preview) && hasFile(box));
      FlexiForm.show(media, !FlexiForm.visible(media));
      return false;
    }
    const uploader = box.querySelector('.fc_file_uploader');
    const owner = window[uploader?.dataset.tagidPrefix];
    if (uploader?.classList.contains('fc_auto_uploader') && owner?.openDashboard) {
      owner.openDashboard(button.dataset.rowno, button);
      return false;
    }
    const opening = !FlexiForm.visible(uploader);
    button.classList.toggle('active', opening);
    button.setAttribute('aria-expanded', String(opening));
    FlexiForm.show(preview, !opening && hasFile(box));
    if (kind !== 'image') box.querySelector('.inlinefile-prv-box')?.classList.toggle('empty', !opening);
    return true;
  }

  function clearUploader(box) {
    box = FlexiForm.element(box);
    box?.querySelectorAll('.fc-upload-result').forEach(button => button.remove());
    box?.querySelectorAll('.fc_file_uploader').forEach(container => {
      const prefix = container.dataset.tagidPrefix;
      const suffix = prefix ? container.id.slice(prefix.length) : '';
      const owner = window[prefix];
      owner?.clearUploader(suffix);
      if (container.classList.contains('fc_auto_uploader') && owner?.toggleUploader) {
        owner.toggleUploader(suffix, 'show');
      } else {
        container.style.display = 'none';
      }
    });
    box?.querySelectorAll('.fc_files_uploader_toggle_btn:not([aria-haspopup])').forEach(button => {
      button.classList.remove('active');
      button.setAttribute('aria-expanded', 'false');
    });
  }

  function uploaded(uploader, result, selector) {
    const container = FlexiForm.element(uploader.settings.container);
    const target = row(container)?.querySelector(selector);
    if (!target) return null;
    let response = result;
    if (!response.data && typeof response.response === 'string') {
      try { response = JSON.parse(response.response); }
      catch { return null; }
    }
    if (response.error) {
      FlexiForm.alert(response.error.message || response.error);
      return null;
    }
    return response.data ? {
      target, file: response.preview ? {...response.data, preview: response.preview} : response.data,
      preview: response.preview || container.querySelector('.plupload_img_preview > img')?.getAttribute('src') || ''
    } : null;
  }

  function setValue(box, selector, value, event) {
    box.querySelectorAll(selector).forEach(input => {
      input.value = value ?? '';
      if (event === 'blur') input.dispatchEvent(new FocusEvent('blur'));
      if (event === 'change') FlexiForm.change(input);
    });
  }

  function setText(box, selector, value, secondLine) {
    box.querySelectorAll(selector).forEach(node => {
      node.textContent = value || '';
      if (secondLine) node.append(document.createElement('br'), secondLine);
    });
  }

  function hasFile(box) {
    // File and Media File fields keep a name or an id, the Image field keeps the stored or the newly selected name
    return !!box.querySelector('.fc_filedata_txt')?.value || Number(box.querySelector('.fc-file-id')?.value) > 0
      || !!box.querySelector('.originalname')?.value || !!box.querySelector('.existingname')?.value;
  }

  function syncFileCard(box) {
    if (box?.querySelector('.fc-file-id')) box.classList.toggle('fc-has-assigned-file', hasFile(box));
  }

  function formatSize(bytes) {
    if (!bytes || Number(bytes) <= 0) return '';
    if (!Number.isFinite(Number(bytes))) return String(bytes);
    const units = ['B', 'KB', 'MB', 'GB', 'TB'];
    const unit = Math.min(units.length - 1, Math.max(0, Math.floor(Math.log(bytes) / Math.log(1024))));
    return new Intl.NumberFormat(document.documentElement.lang || undefined, {maximumFractionDigits: 1})
      .format(Number(bytes) / 1024 ** unit) + ' ' + units[unit];
  }

  function setFileSummary(box, file = {}, merge = false) {
    const summary = box?.querySelector('.fc-asset-summary');
    if (!summary) return;
    const stored = file.filename || '';
    const original = file.filename_original || stored;
    const name = summary.querySelector('.fc-asset-name');
    name.textContent = summary.dataset.header === '1' ? stored : original;
    if (summary.dataset.header === '3' && original !== stored) name.title = stored;
    else name.removeAttribute('title');
    const ext = (file.ext || original.match(/\.([a-z0-9]+)$/i)?.[1] || '').toUpperCase();
    setText(summary, '.fc-asset-tile, .fc-asset-type', ext);
    const title = file.altname;
    setText(summary, '.fc-asset-title', summary.dataset.showTitle === '1' && title !== stored && title !== original ? title : '');
    if (!merge || file.size !== undefined) setText(summary, '.fc-asset-size', formatSize(file.size));
    if (!merge || file.secure !== undefined) {
      summary.querySelector('.fc-asset-secure').hidden = Number(file.secure) !== 1 || Number(file.url) > 0;
    }
    summary.hidden = !name.textContent;
  }

  function clearFile(element, options, key, clearPreview) {
    const box = row(element);
    if (!box) return;
    const hadValue = hasFile(box);
    const previousCount = counter(key)?.value;
    const preview = box.querySelector('.fcfield_preview_box');
    box.querySelectorAll('.field-media-wrapper .button-clear, .clear-btn').forEach(button => button.click());
    FlexiForm.show(preview, false);
    if (!options?.hide_image) {
      clearUploader(box);
      clearPreview?.(box);
      setValue(box, '.fc_filedata_txt, .fc_filedata_title, .fc-file-id, .hasvalue', '');
      const input = box.querySelector('.fc_filedata_txt');
      if (input) delete input.dataset.filename;
      setText(box, '.fc_filedata_storage_name, .fc_filedata_txt_nowrap, .fc_preview_text, .fc_preview_msg', '');
      box.querySelector('.fc_preview_thumb')?.setAttribute('src', placeholder);
      FlexiForm.show(box.querySelector('.fc_media_file_box'));
      if (hadValue && counter(key)?.value === previousCount) changeCount(key, -1);
    }
    if (options?.keep_props) setValue(box, 'input, textarea', '');
    syncFileCard(box);
    if (!hasFile(box)) setFileSummary(box);
  }

  function clearMediaFile(button, emptyPreview, clearPreview) {
    const box = row(button);
    if (!box) return;
    box.querySelector('.fc-upload-result')?.remove();
    const hadValue = hasFile(box);
    const field = box.querySelector('.fc_media_file_box .fc_mediafile');
    const input = box.querySelector('.fc_filedata_txt');
    if (field) field.value = '';
    clearPreview?.(box);
    setValue(box, '.fc_filedata_txt, .fc_filedata_title, .hasvalue', '');
    setValue(box, '.fc-file-id', '0');
    if (input) delete input.dataset.filename;
    setText(box, '.fc_filedata_storage_name, .fc_filedata_txt_nowrap, .fc_preview_text, .fc_preview_msg', '');
    FlexiForm.show(box.querySelector('.fcfield_preview_box'), false);
    box.querySelectorAll('.inline-preview-img, .inline-preview-obj').forEach(preview => {
      preview.setAttribute(preview.matches('img') ? 'src' : 'data', emptyPreview || placeholder);
      FlexiForm.show(preview, false);
    });
    syncFileCard(box);
    setFileSummary(box);
    if (hadValue) changeCount(field?.dataset.config_name || input?.closest('[data-fc-media-key]')?.dataset.fcMediaKey, -1);
  }

  function setFileRemoval(input) {
    const box = row(input);
    if (!box) return;
    box.querySelectorAll('.fc_preview_thumb').forEach(preview => { preview.style.opacity = input.checked ? '0.4' : '1'; });
    box.querySelectorAll('.fc_filedata_txt').forEach(field => { field.style.textDecoration = input.checked ? 'line-through' : ''; });
  }

  function assignFile(id, source, keepModal, key, dialogs, assignPreview, fromFolder = false) {
    const target = document.getElementById(id);
    const box = row(target);
    if (!box || !source?.filename) return false;
    const input = box.querySelector('.fc_filedata_txt');
    key ||= target.dataset.config_name || input?.closest('[data-fc-media-key]')?.dataset.fcMediaKey;
    const file = {...source};
    // The retained preview belongs to the previously uploaded local File.
    if (input?.dataset.filename !== file.filename || Number(box.querySelector('.fc-file-id')?.value) !== Number(file.id)) {
      box.querySelector('.fc-upload-result')?.remove();
    }
    if (!fromFolder) Object.keys(file).forEach(name => {
      if (typeof file[name] !== 'string') return;
      try { file[name] = decodeURIComponent(file[name]); } catch { /* Already decoded. */ }
    });

    const hadValue = hasFile(box);
    if (fromFolder && target !== input) target.value = file.filename;
    const distinctTitle = file.altname && file.altname !== file.filename;
    setValue(box, '.fc-file-id', file.id);
    setText(box, '.fc_filedata_storage_name', file.filename);
    setValue(box, '.fc_filedata_txt', file.filename_original || file.filename, 'blur');
    if (input) {
      input.classList.remove('file_unpublished');
      input.dataset.filename = file.filename;
    }
    setText(box, '.fc_filedata_txt_nowrap', distinctTitle || fromFolder ? file.filename : '', distinctTitle ? file.altname : '');
    FlexiForm.show(box.querySelector('.fc_filedata_txt_nowrap'));
    setValue(box, '.fc_filedata_title', file.filename_original || file.filename);

    const previewBox = box.querySelector('.fcfield_preview_box');
    box.querySelector('.fc_preview_thumb')?.setAttribute('src', file.preview || placeholder);
    const showImage = file.preview && (!fromFolder || /\.(?:jpe?g|gif|png|webp|bmp|ico|xcf|odg|wbmp)(?:[?#]|$)/i.test(file.filename));
    setText(box, '.fc_preview_text', showImage ? '' : String(file.ext || file.filename.split('.').pop()).toUpperCase());
    if (fromFolder) {
      const inlineImage = box.querySelector('img.inline-preview-img');
      const inlineObject = box.querySelector('object.inline-preview-obj');
      inlineImage?.setAttribute('src', showImage ? file.preview : placeholder);
      inlineObject?.setAttribute('data', !showImage && file.preview ? file.preview : '');
      FlexiForm.show(inlineImage, !!showImage);
      FlexiForm.show(inlineObject, !showImage && !!file.preview);
    } else if (keepModal != 2) {
      if (showImage) FlexiForm.show(previewBox);
      clearUploader(box);
    }
    if (!showImage && previewBox?.classList.contains('auto')) FlexiForm.show(previewBox, false);
    else if (previewBox) FlexiForm.show(previewBox);

    setValue(box, '.fc_filetitle', fromFolder ? file.filename : file.altname, 'blur');
    setValue(box, '.fc_filelang', file.language, 'change');
    setValue(box, '.fc_filedesc', file.description);
    resetRemoval(box.querySelector('.inlinefile-del'));
    setFileSummary(box, file);
    assignPreview?.(box, input, file, key);
    syncFileCard(box);
    changeCount(key, hadValue ? 0 : 1);
    if (!keepModal) dialogs?.[key]?.dialog('close');
    return true;
  }

  const pendingUploaders = new WeakSet();
  function showUploader(id) {
    const box = row(document.getElementById(id));
    syncFileCard(box);
    if (box && !hasFile(box)) {
      FlexiForm.show(box.querySelector('.fcfield_preview_box'), false);
    }
    const uploader = box?.querySelector('.fc_file_uploader');
    if (!uploader || pendingUploaders.has(uploader)) return;
    pendingUploaders.add(uploader);
    let attempts = 0;
    const openWhenReady = () => {
      if (!uploader.isConnected) { pendingUploaders.delete(uploader); return; }
      if (window[uploader.dataset.tagidPrefix]) {
        pendingUploaders.delete(uploader);
        const prefix = uploader.dataset.tagidPrefix;
        if (uploader.classList.contains('fc_auto_uploader') && window[prefix].toggleUploader) {
          window[prefix].toggleUploader(uploader.id.slice(prefix.length), 'show');
        } else if (getComputedStyle(uploader).display === 'none') {
          box.querySelector('.fc_files_uploader_toggle_btn')?.click();
        }
      } else if (++attempts < 40) {
        window.setTimeout(openWhenReady, 50);
      } else {
        pendingUploaders.delete(uploader);
      }
    };
    openWhenReady();
  }

  return { placeholder, row, changeCount, resetRemoval, beforeToggle, clearUploader, uploaded,
    setValue, setText, formatSize, setFileSummary, clearFile, clearMediaFile, setFileRemoval, assignFile, showUploader };
})();
