let currentTeamId = null;
let userPhotoFile = null;
let teamPhotoFile = null;

const api = async (path, options = {}) => {
    const doFetch = async (url) => {
        const res = await fetch(url, {
            headers: { 'Content-Type': 'application/json' },
            ...options,
        });
        let body = {};
        try { body = await res.json(); } catch { body = {}; }
        return { res, body };
    };

    // Tenta em /api primeiro
    let { res, body } = await doFetch(`/api/${path}`);
    if (res.status === 404) {
        // Fallback para /public/api em hosts onde API não está na raiz
        ({ res, body } = await doFetch(`/public/api/${path}`));
    }
    if (!res.ok) throw body;
    return body;
};

function nextStep(step) {
    // Hide all steps
    document.querySelectorAll('.step-content').forEach(el => el.classList.remove('active'));
    document.querySelectorAll('.step').forEach(el => el.classList.remove('active'));
    
    // Show target step
    document.getElementById(`step-${step}`).classList.add('active');
    document.getElementById(`step-indicator-${step}`).classList.add('active');
    
    // Mark previous steps as completed
    for (let i = 1; i < step; i++) {
        document.getElementById(`step-indicator-${i}`).classList.add('completed');
    }
    
    window.scrollTo(0, 0);
}

function prevStep(step) {
    nextStep(step);
}

async function saveTeamAndFinish() {
    const form = document.getElementById('form-team');
    const formData = new FormData(form);
    
    const data = {
        name: formData.get('name'),
        city: formData.get('city'),
        mascot: formData.get('mascot'),
        conference: formData.get('conference'),
        photo_url: teamPhotoFile ? await convertToBase64(teamPhotoFile) : null
    };
    
    if (!data.name || !data.city || !data.conference) {
        alert('Por favor, preencha nome, cidade e conferência do time.');
        return;
    }
    
    try {
        const result = await api('team.php', {
            method: 'POST',
            body: JSON.stringify(data)
        });
        
        currentTeamId = result.team_id;

        // Redireciona para dashboard
        window.location.href = '/dashboard.php';
    } catch (err) {
        /* "Você já tem time" não é erro pra mostrar e deixar a pessoa parada
           nesta tela — é o sinal de que ela recebeu uma cadeira enquanto o
           onboarding estava aberto. O lugar dela é o painel. */
        if (err && err.ja_tem_time) {
            alert(err.error);
            window.location.href = '/dashboard.php';
            return;
        }
        alert(err.error || 'Erro ao criar time');
    }
}

function convertToBase64(file) {
    return new Promise((resolve, reject) => {
        const reader = new FileReader();
        reader.onload = () => resolve(reader.result);
        reader.onerror = reject;
        reader.readAsDataURL(file);
    });
}

// User photo upload preview
document.getElementById('user-photo-upload')?.addEventListener('change', function(e) {
    const file = e.target.files[0];
    if (file) {
        userPhotoFile = file;
        const reader = new FileReader();
        reader.onload = function(event) {
            document.getElementById('user-photo-preview').src = event.target.result;
        };
        reader.readAsDataURL(file);
    }
});

// Team photo upload preview
document.getElementById('team-photo-upload')?.addEventListener('change', function(e) {
    const file = e.target.files[0];
    if (file) {
        teamPhotoFile = file;
        const reader = new FileReader();
        reader.onload = function(event) {
            document.getElementById('team-photo-preview').src = event.target.result;
        };
        reader.readAsDataURL(file);
    }
});
