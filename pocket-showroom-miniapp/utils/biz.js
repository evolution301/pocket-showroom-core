const checkCloudAvailable = () => {
    if (!wx.cloud) {
        console.error('请使用 2.2.3 或以上的基础库以使用云能力')
        return false
    }
    return true
}

const showContactOptions = (phone, wechat) => {
    const itemList = []
    if (phone) itemList.push('拨打电话: ' + phone)
    if (wechat) itemList.push('复制微信号: ' + wechat)

    if (itemList.length === 0) {
        wx.showToast({
            title: '暂无联系方式',
            icon: 'none'
        })
        return
    }

    wx.showActionSheet({
        itemList: itemList,
        success(res) {
            const tapIndex = res.tapIndex
            const selected = itemList[tapIndex]
            if (selected.startsWith('拨打电话')) {
                handlePhone(phone)
            } else if (selected.startsWith('复制微信号')) {
                handleWeChat(wechat)
            }
        },
        fail(res) {
            console.log(res.errMsg)
        }
    })
}



const handleWeChat = (wechatId) => {
    if (!wechatId) return;
    wx.setClipboardData({
        data: wechatId,
        success: () => wx.showToast({ title: 'WeChat ID copied', icon: 'success' })
    });
};

const handleEmail = (email) => {
    if (!email) return;
    wx.setClipboardData({
        data: email,
        success: () => wx.showToast({ title: 'Email copied', icon: 'success' })
    });
};

const handlePhone = (phone) => {
    if (!phone) return;
    wx.makePhoneCall({
        phoneNumber: phone,
        fail: () => { }
    });
};

module.exports = {
    checkCloudAvailable,
    showContactOptions,
    handleWeChat,
    handleEmail,
    handlePhone
}
