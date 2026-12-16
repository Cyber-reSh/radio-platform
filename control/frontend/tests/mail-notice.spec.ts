import { describe, expect, it } from 'vitest'
import { mount } from '@vue/test-utils'
import MailSentNotice from '../src/components/MailSentNotice.vue'
import { session } from '../src/session'

describe('MailSentNotice', () => {
  it('hängt den Spam-Hinweis an, wenn er fehlt', () => {
    session.meta = null
    const wrapper = mount(MailSentNotice, { props: { title: 'Verschickt', message: 'Wir haben dir eine Mail geschickt.' } })
    expect(wrapper.text()).toContain('Spam- oder Werbeordner')
  })

  it('verdoppelt den Hinweis nicht', () => {
    const notice = 'Falls die Mail nicht ankommt, sieh bitte auch im Spam- oder Werbeordner nach.'
    const wrapper = mount(MailSentNotice, { props: { title: 'Verschickt', message: `Mail ist raus. ${notice}` } })
    expect(wrapper.text().split('Werbeordner').length).toBe(2)
  })
})
