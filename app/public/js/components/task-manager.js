// ============================================================
// task-manager.js -- Composant Gestionnaire de Tâches Globale
// Extrait de components/global-task-manager.html.php
// ============================================================

/* global window, document, fetch, FormData */

(function () {
    let globalTaskInterval = null;
    let currentTrackingJobId = null;
    let taskManagerMinimized = true;

    window.toggleTaskManager = function () {
        const tm = document.getElementById('global-task-manager');
        const icon = document.getElementById('task-manager-toggle-icon');
        if (!tm || !icon) return;

        if (taskManagerMinimized) {
            tm.classList.remove('minimized');
            icon.classList.remove('fa-chevron-up');
            icon.classList.add('fa-chevron-down');
        } else {
            tm.classList.add('minimized');
            icon.classList.remove('fa-chevron-down');
            icon.classList.add('fa-chevron-up');
        }
        taskManagerMinimized = !taskManagerMinimized;
    };

    function startGlobalTaskTracking() {
        if (globalTaskInterval) return;
        
        const tm = document.getElementById('global-task-manager');
        const icon = document.getElementById('task-manager-toggle-icon');
        if (tm) tm.classList.add('minimized');
        if (icon) icon.className = 'fa fa-chevron-up';
        taskManagerMinimized = true;

        globalTaskInterval = setInterval(fetchActiveJobs, 3000);
        fetchActiveJobs();
    }

    async function fetchActiveJobs() {
        try {
            const fd = new FormData();
            fd.append('action', 'get_active_jobs');
            const res = await fetch('index.php?studio_process', { method: 'POST', body: fd });
            const data = await res.json();
            
            if (data.success && data.jobs) {
                renderTaskManager(data.jobs);
            }
        } catch (e) {
            console.error((window.CONFIG && window.CONFIG.translations && window.CONFIG.translations['js.task_manager.erreur_task_manager'] || "Erreur Task Manager:"), e);
        }
    }

    function renderTaskManager(jobs) {
        const tm = document.getElementById('global-task-manager');
        const tmBody = document.getElementById('task-manager-body');
        const tmCount = document.getElementById('task-manager-count');
        
        if (!tm || !tmBody || !tmCount) return;

        if (jobs.length === 0) {
            tm.style.display = 'none';
            currentTrackingJobId = null;
            return;
        }
        
        tm.style.display = 'flex';
        tmCount.innerText = jobs.length;
        
        let html = '';
        let trackingJobExists = false;

        jobs.forEach(job => {
            let statusHtml = '';
            let actionHtml = '';
            
            if (job.status === 'processing' || job.status === 'pending') {
                statusHtml = '<i class="fa fa-spinner fa-spin text-primary"></i> Traitement en cours...';
            } else if (job.status === 'done') {
                statusHtml = '<i class="fa fa-check-circle text-success"></i> Terminé';
                if (job.download_url && job.download_url !== 'null' && job.download_url !== 'undefined') {
                    actionHtml += `<a href="${job.download_url}" class="btn btn-success btn-xs task-download-btn" target="_blank" onclick="setTimeout(window.fetchActiveJobs, 1000)"><i class="fa fa-download"></i> Télécharger</a>`;
                    try {
                        const fileParam = new URLSearchParams(job.download_url.split('?')[1]).get('file');
                        if (fileParam && fileParam.toLowerCase().endsWith('.pdf')) {
                            actionHtml += ` <a href="?studio&file=${encodeURIComponent(fileParam)}" class="btn btn-primary btn-xs task-download-btn"><i class="fa fa-edit"></i> Ouvrir dans le Studio</a>`;
                        }
                    } catch(e) {}
                }
                actionHtml += ` <button type="button" class="btn btn-default btn-xs task-download-btn" onclick="deleteJob('${job.job_id}'); event.stopPropagation();"><i class="fa fa-times"></i> Fermer</button>`;
            } else if (job.status === 'error') {
                statusHtml = '<i class="fa fa-times-circle text-danger"></i> Erreur';
                actionHtml += ` <button type="button" class="btn btn-default btn-xs task-download-btn" onclick="deleteJob('${job.job_id}'); event.stopPropagation();"><i class="fa fa-times"></i> Fermer</button>`;
            }

            let displayName = job.filename || job.originalName || job.job_id || 'Tâche';
            
            html += `
                <div class="task-item">
                    <div class="task-title" title="${displayName}">${displayName.length > 30 ? displayName.substring(0,27)+'...' : displayName}</div>
                    <div class="task-status">${statusHtml}</div>
                    ${actionHtml}
                </div>
            `;
            
            if (currentTrackingJobId === job.job_id) {
                trackingJobExists = true;
            }
        });
        
        tmBody.innerHTML = html;
        
        if (!trackingJobExists && jobs.length > 0) {
            const pendingJob = jobs.find(j => j.status === 'processing' || j.status === 'pending');
            currentTrackingJobId = pendingJob ? pendingJob.job_id : jobs[0].job_id;
        }
        
        if (currentTrackingJobId && !taskManagerMinimized) {
            fetchJobLogs(currentTrackingJobId);
        }
    }

    async function fetchJobLogs(jobId) {
        try {
            const fd = new FormData();
            fd.append('action', 'ocr_status');
            fd.append('job_id', jobId);
            const res = await fetch('index.php?studio_process', { method: 'POST', body: fd });
            const data = await res.json();
            
            const tmLogsWrapper = document.getElementById('task-manager-logs-wrapper');
            const tmLogs = document.getElementById('task-manager-logs');
            if (data.success && data.job && data.job.logs) {
                if (tmLogsWrapper) tmLogsWrapper.style.display = 'block';
                if (tmLogs) tmLogs.style.display = 'block';

                // Ne mettre à jour le DOM que si le contenu a réellement changé
                // pour ne pas écraser la sélection souris de l'utilisateur
                if (tmLogs && tmLogs.innerText !== data.job.logs) {
                    const selection = window.getSelection();
                    const hasSelection = selection.rangeCount > 0 && selection.containsNode(tmLogs, true) && selection.toString().length > 0;
                    if (hasSelection) return;

                    const shouldAutoScroll = (tmLogs.scrollTop + tmLogs.clientHeight >= tmLogs.scrollHeight - 30) || tmLogs.innerText === '';
                    tmLogs.innerText = data.job.logs;
                    if (shouldAutoScroll) {
                        tmLogs.scrollTop = tmLogs.scrollHeight;
                    }
                }
            } else {
                if (tmLogsWrapper) tmLogsWrapper.style.display = 'none';
                else if (tmLogs) tmLogs.style.display = 'none';
            }
        } catch (e) {
            // Ignore errors
        }
    }

    window.copyTaskLogs = async function (e) {
        if (e) e.stopPropagation();
        const tmLogs = document.getElementById('task-manager-logs');
        const copyBtn = document.getElementById('task-manager-copy-btn');
        if (!tmLogs || !tmLogs.innerText) return;

        const textToCopy = tmLogs.innerText;
        try {
            let success = false;
            if (navigator.clipboard && navigator.clipboard.writeText) {
                await navigator.clipboard.writeText(textToCopy);
                success = true;
            } else {
                const ta = document.createElement('textarea');
                ta.value = textToCopy;
                ta.style.position = 'fixed';
                ta.style.opacity = '0';
                document.body.appendChild(ta);
                ta.select();
                success = document.execCommand('copy');
                document.body.removeChild(ta);
            }
            if (!success) throw new Error('Copie échouée');

            if (copyBtn && !copyBtn.dataset.isCopied) {
                const origHtml = copyBtn.dataset.origHtml || copyBtn.innerHTML;
                copyBtn.dataset.origHtml = origHtml;
                copyBtn.dataset.isCopied = "true";
                const copiedLabel = copyBtn.dataset.copiedLabel || (window.CONFIG && window.CONFIG.translations && window.CONFIG.translations['global_task_manager.copied']) || 'Copié !';
                copyBtn.innerHTML = '<i class="fa fa-check text-success"></i> ' + copiedLabel;
                setTimeout(() => {
                    copyBtn.innerHTML = origHtml;
                    delete copyBtn.dataset.isCopied;
                }, 2000);
            }
        } catch (err) {
            console.error('Erreur lors de la copie des logs :', err);
        }
    };

    window.deleteJob = async function (jobId) {
        try {
            const fd = new FormData();
            fd.append('action', 'delete_job');
            fd.append('job_id', jobId);
            await fetch('index.php?studio_process', { method: 'POST', body: fd });
            
            if (currentTrackingJobId === jobId) {
                currentTrackingJobId = null;
                const tmLogsWrapper = document.getElementById('task-manager-logs-wrapper');
                const tmLogs = document.getElementById('task-manager-logs');
                if (tmLogsWrapper) tmLogsWrapper.style.display = 'none';
                else if (tmLogs) tmLogs.style.display = 'none';
                if (tmLogs) tmLogs.innerText = '';
            }
            fetchActiveJobs();
        } catch(e) {
            console.error((window.CONFIG && window.CONFIG.translations && window.CONFIG.translations['js.task_manager.erreur_deletejob'] || "Erreur deleteJob"), e);
        }
    };

    window.deleteAllJobs = async function (e) {
        if (e) e.stopPropagation();
        try {
            const fd = new FormData();
            fd.append('action', 'delete_all_jobs');
            await fetch('index.php?studio_process', { method: 'POST', body: fd });

            currentTrackingJobId = null;
            const tmLogsWrapper = document.getElementById('task-manager-logs-wrapper');
            const tmLogs = document.getElementById('task-manager-logs');
            if (tmLogsWrapper) tmLogsWrapper.style.display = 'none';
            else if (tmLogs) tmLogs.style.display = 'none';
            if (tmLogs) tmLogs.innerText = '';
            fetchActiveJobs();
        } catch (err) {
            console.error((window.CONFIG && window.CONFIG.translations && window.CONFIG.translations['js.task_manager.erreur_deletejob'] || "Erreur deleteAllJobs"), err);
        }
    };

    window.fetchActiveJobs = fetchActiveJobs;

    document.addEventListener('DOMContentLoaded', startGlobalTaskTracking);
})();
