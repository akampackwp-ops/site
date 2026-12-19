jQuery(document).ready(function ($) {

    const CHAT_STORAGE_KEY = 'company_ai_chat_messages';
    const USER_STORAGE_KEY = 'company_ai_user_info';














fetch('/fa/wp-json/ai-chatbot/v1/version')
  .then(res => res.json())
  .then(server => {
    let localVersion = localStorage.getItem('ai_chat_version');

    if (localVersion !== server.version) {
        localStorage.removeItem('company_ai_chat_messages');
        localStorage.removeItem('company_ai_user_info');
        localStorage.setItem('ai_chat_version', server.version);
    }
  });



    // افزودن چت‌باکس به صفحه
   $('body').append(`
    <!-- آیکون چت -->
    <div id="ai-chat-launcher">
    	<img draggable="false" role="img" class="emoji" src="http://localhost/fa/wp-content/plugins/company-ai-chatbot/comment.svg">
    </div>

    <!-- باکس چت -->
    <div id="ai-chat" class="closed">
        <div id="ai-header">
            <span>پشتیبانی آنلاین</span>
            <span id="ai-close">✕</span>
        </div>
        <div id="ai-body"></div>

        <div id="ai-user-info">
            <input type="text" id="ai-name" placeholder="نام و نام خانوادگی">
            <input type="text" id="ai-phone" placeholder="شماره موبایل">
        </div>

        <div id="ai-input-box">
            <input type="text" id="ai-input" placeholder="پیام خود را بنویسید و Enter بزنید...">
        </div>
    </div>
`);


// باز کردن چت
$('#ai-chat-launcher').on('click', function () {
    $('#ai-chat').removeClass('closed');
    $(this).hide();
});

// بستن چت
$('#ai-close').on('click', function () {
    $('#ai-chat').addClass('closed');
    $('#ai-chat-launcher').show();
});




    /* ================= LOAD USER INFO ================= */
    let savedUser = JSON.parse(localStorage.getItem(USER_STORAGE_KEY) || 'null');
    if (savedUser) {
        $('#ai-user-info').hide();
        $('#ai-name').val(savedUser.name);
        $('#ai-phone').val(savedUser.phone);
    }

    /* ================= LOAD CHAT HISTORY ================= */
    let savedMessages = JSON.parse(localStorage.getItem(CHAT_STORAGE_KEY) || '[]');
    savedMessages.forEach(msg => {
        addMessageToBody(msg.type, msg.text, false);
    });

    $('#ai-body').scrollTop($('#ai-body')[0].scrollHeight);

    /* ================= SEND MESSAGE ================= */
    $('#ai-input').on('keypress', function (e) {
        if (e.which === 13 && $(this).val().trim() !== '') {

            let question = $(this).val();
            let name = $('#ai-name').val();
            let phone = $('#ai-phone').val();

            if (!savedUser) {
                if (!name || !phone) {
                    alert('لطفاً نام و شماره موبایل را وارد کنید');
                    return;
                }
                savedUser = { name, phone };
                localStorage.setItem(USER_STORAGE_KEY, JSON.stringify(savedUser));
                $('#ai-user-info').hide();
            }

            addMessageToBody('me', question);
            $(this).val('');

            fetch('/fa/wp-json/ai-chatbot/v1/ask', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({
                    question: question,
                    name: savedUser.name,
                    phone: savedUser.phone
                })
            })
            .then(res => res.json())
            .then(data => {
                let reply = data.reply || 'پاسخی دریافت نشد';
                addMessageWithTyping('bot', reply, 20);
            })
            .catch(() => {
                addMessageToBody('bot error', 'خطا در ارتباط با سرور');
            });
        }
    });

    /* ================= HELPERS ================= */
    function addMessageToBody(type, text, save=true) {
        let msgEl = $(`<div class="ai-msg ${type}"></div>`);
        msgEl.css('white-space','pre-line'); // حفظ line break
        msgEl.html(escapeHtmlWithEmoji(text));
        $('#ai-body').append(msgEl);

        if(save){
            let messages = JSON.parse(localStorage.getItem(CHAT_STORAGE_KEY) || '[]');
            messages.push({ type, text });
            localStorage.setItem(CHAT_STORAGE_KEY, JSON.stringify(messages));
        }

        $('#ai-body').scrollTop($('#ai-body')[0].scrollHeight);
    }

    function addMessageWithTyping(type, text, speed = 20) {
        let msgEl = $(`<div class="ai-msg ${type}"></div>`);
        msgEl.css('white-space','pre-line');
        $('#ai-body').append(msgEl);

        let lines = text.split('\n').map(l => l.trim()).filter(l=>l.length);
        let i = 0, lineIndex = 0, charIndex = 0;
        let currentLine = lines[0] || '';
        let interval = setInterval(() => {
            let displayText = lines.slice(0, lineIndex).join('\n');
            displayText += (lineIndex > 0 ? '\n' : '') + currentLine.substring(0, charIndex + 1);
            msgEl.html(escapeHtmlWithEmoji(displayText));

            charIndex++;
            if(charIndex >= currentLine.length){
                lineIndex++;
                charIndex = 0;
                currentLine = lines[lineIndex] || '';
                if(lineIndex >= lines.length){
                    clearInterval(interval);
                    let messages = JSON.parse(localStorage.getItem(CHAT_STORAGE_KEY) || '[]');
                    messages.push({ type, text });
                    localStorage.setItem(CHAT_STORAGE_KEY, JSON.stringify(messages));
                }
            }
            $('#ai-body').scrollTop($('#ai-body')[0].scrollHeight);
        }, speed);
    }

    function escapeHtmlWithEmoji(text) {
        return text.replace(/&/g, "&amp;")
                   .replace(/</g, "&lt;")
                   .replace(/>/g, "&gt;")
                   .replace(/"/g, "&quot;")
                   .replace(/'/g, "&#039;");
    }

});
