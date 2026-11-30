<div class="col-12">
    <div class="border rounded-3 p-3 bg-light">
        <label for="supporting-evidence" class="form-label fw-bold"><i class="bi bi-paperclip me-1"></i>Supporting Evidence (optional)</label>
        <input class="form-control" type="file" name="supporting_evidence[]" id="supporting-evidence" multiple
            accept=".jpg,.jpeg,.png,.gif,.webp,.pdf,.doc,.docx,.xls,.xlsx,.mp4">
        <div class="form-text">Photos, PDF, Word, Excel or MP4. Up to <?= (int)MAX_ATTACHMENTS ?> files, <?= round(MAX_UPLOAD_BYTES/1048576,1) ?> MB each, subject to server upload limits. Choose files or drop them onto the file input.</div>
        <div id="evidence-selection" class="mt-2" aria-live="polite"></div>
        <div class="form-check mt-2"><input class="form-check-input" type="checkbox" name="publish_evidence" value="1" id="publish-evidence"><label class="form-check-label" for="publish-evidence">Allow citizens to view these files</label></div>
        <div class="form-text">Only select this for non-confidential evidence. The associated remark must also be public.</div>
    </div>
</div>
<script>
(function(){
    const input=document.getElementById('supporting-evidence'), list=document.getElementById('evidence-selection');
    if(!input||!list)return;
    let urls=[];
    function render(){
        urls.forEach(u=>URL.revokeObjectURL(u));urls=[];list.replaceChildren();
        Array.from(input.files).forEach((file,index)=>{
            const row=document.createElement('div');row.className='d-flex align-items-center gap-2 mb-2';
            if(/^image\/(jpeg|png|gif|webp)$/.test(file.type)){
                const img=document.createElement('img');const u=URL.createObjectURL(file);urls.push(u);img.src=u;img.alt='';img.style.cssText='width:52px;height:52px;object-fit:cover;border-radius:6px';row.append(img);
            }
            const label=document.createElement('span');label.className='small text-break flex-grow-1';label.textContent=file.name+' ('+Math.ceil(file.size/1024)+' KB)';row.append(label);
            if(typeof DataTransfer==='function'){
                const remove=document.createElement('button');remove.type='button';remove.className='btn btn-sm btn-outline-secondary';remove.textContent='Remove';remove.onclick=()=>{const dt=new DataTransfer();Array.from(input.files).filter((_,i)=>i!==index).forEach(f=>dt.items.add(f));input.files=dt.files;render();};row.append(remove);
            }
            list.append(row);
        });
    }
    input.addEventListener('change',render);
})();
</script>
