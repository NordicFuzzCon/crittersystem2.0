import { Controller } from '@hotwired/stimulus';

/**
 * @class ShiftCopyController
 * @description A Stimulus controller that handles copying shift details to the clipboard and displaying success or failure toasts.
 */
export default class extends Controller {
  static targets = ['status', 'successToast', 'failureToast'];
  static values = {
    title: String,
    time: String,
    location: String,
    description: String,
    contact: String,
    amount: String,
    uuid: String,
    successMessage: String,
    failureMessage: String,
  };

  async copy() {
    const copied = await (async () => {
      try {
        await navigator.clipboard.writeText(this.buildCopyText());
        return true;
      } catch (error) {
        console.error('Could not copy shift details to clipboard.', error);
        return false;
      }
    })();

    this.statusTarget.textContent = copied ? this.successMessageValue : this.failureMessageValue;
    this.showToast(copied ? this.successToastTarget : this.failureToastTarget);
  }

  showToast(target) {
    const toastElement = target.querySelector('.toast');
    if (!toastElement || !window.bootstrap?.Toast) {
      throw new Error('The shift-copy toast could not be initialized.');
    }

    window.bootstrap.Toast.getOrCreateInstance(toastElement).show();
  }

  buildCopyText() {
    return `#SOUP \r\n` +
      `Title: ${this.titleValue}\r\n` +
      `Time & Date: ${this.timeValue}\r\n` +
      `Room/Location: ${this.locationValue}\r\n` +
      `Task: ${this.descriptionValue}\r\n` +
      `STEW Contact: ${this.contactValue}\r\n` +
      `SOUP Needed: ${this.amountValue}\r\n` +
      '\r\nPlease make sure to sign-up for this shift using the below link:\r\n' +
      `${window.location.origin}/shifts/${this.uuidValue}`;
  }
}